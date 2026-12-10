<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveAiRun;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orquestador de enriquecimiento con IA (Groq gratuito):
 * - Máximo 5 productos por lote, 1 autoparte por llamada, concurrencia 1.
 * - Detiene el lote inmediatamente ante HTTP 429 o cuota agotada.
 * - Valida estrictamente la respuesta: nunca acepta categorías inventadas, URLs inventadas
 *   ni compatibilidades sin fuente verificable; siempre crea una propuesta para revisión humana.
 */
class AutomotiveAiEnrichmentService
{
    public function __construct(
        private readonly AutomotiveAiQuotaService $quotaService,
    ) {}

    /**
     * @param  list<int>  $partIds
     * @return array{
     *     processed: list<array<string, mixed>>,
     *     stopped_reason: ?string,
     *     batch_limit: int
     * }
     */
    public function enrichBatch(
        AutomotiveBranch $branch,
        array $partIds,
        ?int $meliAccountId,
        User $actor,
        ?AutomotiveAiProvider $providerOverride = null,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $batchLimit = max(1, min(5, (int) config('autopartes.meli.ai_batch_size', 5)));
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $partIds), static fn (int $id): bool => $id > 0)));

        if ($cleanIds === []) {
            throw ValidationException::withMessages(['part_ids' => 'Seleccione al menos una autoparte.']);
        }

        if (count($cleanIds) > $batchLimit) {
            throw ValidationException::withMessages([
                'part_ids' => "El lote máximo inicial permitido es de {$batchLimit} autopartes.",
            ]);
        }

        $provider = $providerOverride ?? new GroqAutomotiveAiProvider();
        $accountScope = $meliAccountId ?? 0;
        $promptVersion = (string) config('autopartes.meli.ai_prompt_version', '2026-12-09.v2');
        $contractVersion = (string) config('autopartes.meli.ai_contract_version', '2.0');

        $parts = AutomotivePart::query()->whereIn('id', $cleanIds)->get()->keyBy('id');
        $processed = [];
        $stoppedReason = null;

        foreach ($cleanIds as $partId) {
            $part = $parts->get($partId);
            if (! $part) {
                $processed[] = ['part_id' => $partId, 'status' => 'not_found', 'error' => 'Autoparte no encontrada.'];

                continue;
            }

            $draft = AutomotiveMeliDraft::query()->firstOrCreate(
                [
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_scope' => $accountScope,
                ],
                [
                    'meli_account_id' => $meliAccountId,
                    'documental_vendor' => $part->vendor_name,
                    'commercial_mpn' => $part->manufacturer_part_number,
                    'commercial_status' => AutomotiveMeliDraft::COMMERCIAL_DRAFT,
                    'ai_status' => AutomotiveMeliDraft::AI_PENDING,
                    'approval_status' => AutomotiveMeliDraft::APPROVAL_UNPREPARED,
                    'media_status' => AutomotiveMeliDraft::MEDIA_PENDING,
                    'media_count' => 0,
                    'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
                    'draft_version' => 1,
                ]
            );

            $candidateCategories = is_array($draft->candidate_categories_json) ? $draft->candidate_categories_json : [];
            $requiredAttributes = is_array($draft->missing_attributes_json) ? $draft->missing_attributes_json : [];
            $publicPayload = AutomotiveAiPayloadSanitizer::buildPublicPayload($part, $draft, $candidateCategories, $requiredAttributes);
            $inputHash = AutomotiveAiPayloadSanitizer::computeInputHash($publicPayload);

            // 1. Verificar caché por (input_hash, provider, model, prompt_version)
            $cached = $this->quotaService->findCachedRun($inputHash, $provider->name(), $provider->model(), $promptVersion);
            if ($cached && is_array($cached->response_payload_json)) {
                $cacheRun = AutomotiveAiRun::create([
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_scope' => $accountScope,
                    'quota_scope' => $this->quotaService->quotaScopeKey(),
                    'provider' => $provider->name(),
                    'model' => $provider->model(),
                    'prompt_version' => $promptVersion,
                    'input_hash' => $inputHash,
                    'status' => AutomotiveAiRun::STATUS_CACHED,
                    'cache_hit' => true,
                    'response_payload_json' => $cached->response_payload_json,
                    'requested_by' => (int) $actor->getKey(),
                    'started_at' => now(),
                    'finished_at' => now(),
                ]);

                $proposal = $this->storeProposalFromSanitizedOutput(
                    $branch,
                    $part,
                    $draft,
                    $meliAccountId,
                    $accountScope,
                    $cacheRun,
                    $cached->response_payload_json,
                    $candidateCategories,
                    $contractVersion,
                    $actor
                );

                $processed[] = [
                    'part_id' => $partId,
                    'code' => $part->code,
                    'status' => 'cached',
                    'cache_hit' => true,
                    'proposal_id' => $proposal->id,
                    'warnings' => $proposal->warnings_json ?? [],
                ];

                continue;
            }

            // 2. Adquirir slot atómico de cuota y concurrencia
            $slot = $this->quotaService->acquireSlot(
                $branch,
                (int) $part->getKey(),
                $accountScope,
                $provider->name(),
                $provider->model(),
                $promptVersion,
                $inputHash,
                $actor
            );

            if (! $slot['allowed'] || ! $slot['run']) {
                $draft->update([
                    'ai_status' => $slot['status'] === AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED
                        ? AutomotiveMeliDraft::AI_QUOTA_EXHAUSTED
                        : AutomotiveMeliDraft::AI_ERROR,
                    'last_error' => $slot['reason'],
                    'last_error_at' => now(),
                ]);

                $processed[] = [
                    'part_id' => $partId,
                    'code' => $part->code,
                    'status' => $slot['status'],
                    'error' => $slot['reason'],
                ];

                if ($slot['status'] === AutomotiveAiRun::STATUS_QUOTA_EXHAUSTED) {
                    $stoppedReason = $slot['reason'];

                    break;
                }

                continue;
            }

            /** @var AutomotiveAiRun $run */
            $run = $slot['run'];
            $draft->update(['ai_status' => AutomotiveMeliDraft::AI_INVESTIGATING]);

            $startedAtMs = (int) round(microtime(true) * 1000);
            try {
                $result = $provider->enrichPart($publicPayload);
            } catch (Throwable $e) {
                $run->update([
                    'status' => AutomotiveAiRun::STATUS_FAILED,
                    'http_attempts' => max(1, (int) $run->http_attempts),
                    'duration_ms' => max(0, (int) round(microtime(true) * 1000) - $startedAtMs),
                    'error_message' => $e->getMessage(),
                    'finished_at' => now(),
                ]);
                $this->quotaService->releaseSlot($run);
                $draft->update([
                    'ai_status' => AutomotiveMeliDraft::AI_ERROR,
                    'last_error' => $e->getMessage(),
                    'last_error_at' => now(),
                ]);

                throw $e;
            }

            $durationMs = max(0, (int) round(microtime(true) * 1000) - $startedAtMs);
            $usage = $result['usage'] ?? ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            $httpAttempts = max(1, (int) ($result['http_attempts'] ?? 1));
            $retryAfter = isset($result['retry_after_seconds']) ? (int) $result['retry_after_seconds'] : null;
            $rateHeaders = is_array($result['ratelimit_headers'] ?? null) ? $result['ratelimit_headers'] : [];

            if (($result['status'] ?? 'failed') === 'rate_limited') {
                $run->update([
                    'status' => AutomotiveAiRun::STATUS_RATE_LIMITED,
                    'http_status' => 429,
                    'http_attempts' => $httpAttempts,
                    'duration_ms' => $durationMs,
                    'error_message' => $result['error'] ?? 'HTTP 429',
                    'finished_at' => now(),
                ]);
                $this->quotaService->releaseSlot($run, $retryAfter ?? 60, $rateHeaders, $result['error'] ?? 'HTTP 429');
                $draft->update([
                    'ai_status' => AutomotiveMeliDraft::AI_QUOTA_EXHAUSTED,
                    'last_error' => $result['error'] ?? 'HTTP 429',
                    'last_error_at' => now(),
                ]);
                $processed[] = [
                    'part_id' => $partId,
                    'code' => $part->code,
                    'status' => 'rate_limited',
                    'error' => $result['error'] ?? 'HTTP 429',
                ];
                $stoppedReason = $result['error'] ?? 'HTTP 429: cuota agotada, lote detenido.';

                break;
            }

            if (($result['status'] ?? 'failed') !== 'completed' || ! is_array($result['data'] ?? null)) {
                $run->update([
                    'status' => AutomotiveAiRun::STATUS_FAILED,
                    'http_status' => $result['http_status'] ?? null,
                    'http_attempts' => $httpAttempts,
                    'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                    'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                    'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
                    'duration_ms' => $durationMs,
                    'error_message' => $result['error'] ?? 'Respuesta inválida de IA.',
                    'finished_at' => now(),
                ]);
                $this->quotaService->releaseSlot($run, $retryAfter, $rateHeaders);
                $draft->update([
                    'ai_status' => AutomotiveMeliDraft::AI_ERROR,
                    'last_error' => $result['error'] ?? 'Respuesta inválida de IA.',
                    'last_error_at' => now(),
                ]);
                $processed[] = [
                    'part_id' => $partId,
                    'code' => $part->code,
                    'status' => 'failed',
                    'error' => $result['error'] ?? 'Respuesta inválida de IA.',
                ];

                continue;
            }

            $sanitizedResult = $this->validateAndSanitizeGroqOutput($result['data'], $candidateCategories);

            $run->update([
                'status' => AutomotiveAiRun::STATUS_COMPLETED,
                'http_status' => $result['http_status'] ?? 200,
                'http_attempts' => $httpAttempts,
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
                'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
                'duration_ms' => $durationMs,
                'response_payload_json' => $sanitizedResult['clean_payload'],
                'finished_at' => now(),
            ]);
            $this->quotaService->releaseSlot($run, $retryAfter, $rateHeaders);

            $proposal = $this->storeProposalFromSanitizedOutput(
                $branch,
                $part,
                $draft,
                $meliAccountId,
                $accountScope,
                $run,
                $sanitizedResult['clean_payload'],
                $candidateCategories,
                $contractVersion,
                $actor,
                $sanitizedResult['warnings']
            );

            $processed[] = [
                'part_id' => $partId,
                'code' => $part->code,
                'status' => 'completed',
                'cache_hit' => false,
                'proposal_id' => $proposal->id,
                'warnings' => $proposal->warnings_json ?? [],
            ];
        }

        return [
            'processed' => $processed,
            'stopped_reason' => $stoppedReason,
            'batch_limit' => $batchLimit,
        ];
    }

    /**
     * Valida la salida de Groq sin búsqueda web:
     * - Rechaza cualquier categoría MLM que no esté en los candidatos reales de ML.
     * - Rechaza URLs inventadas y compatibilidades sin fuente verificable.
     * - Fuerza needs_human_review=true cuando haya advertencias o falta de información.
     *
     * @param  array<string, mixed>  $raw
     * @param  list<array<string, mixed>>  $candidateCategories
     * @return array{clean_payload: array<string, mixed>, warnings: list<string>}
     */
    private function validateAndSanitizeGroqOutput(array $raw, array $candidateCategories): array
    {
        $warnings = [];

        $allowedCategoryIds = array_values(array_filter(array_map(
            static fn ($c): ?string => is_array($c) && ! empty($c['category_id']) ? (string) $c['category_id'] : null,
            $candidateCategories
        )));

        $selectedCat = isset($raw['selected_category_id']) && is_string($raw['selected_category_id'])
            ? trim($raw['selected_category_id'])
            : null;
        if ($selectedCat === '') {
            $selectedCat = null;
        }

        if ($selectedCat !== null && ! in_array($selectedCat, $allowedCategoryIds, true)) {
            $warnings[] = "Se descartó la categoría [{$selectedCat}] porque no pertenece a los candidatos reales consultados en Mercado Libre.";
            $selectedCat = null;
        }

        // Groq sin herramientas web NO puede afirmar compatibilidades respaldadas por fuentes de Internet.
        $rawCompat = is_array($raw['compatibilities'] ?? null) ? $raw['compatibilities'] : [];
        if (count($rawCompat) > 0) {
            $warnings[] = 'Se omitieron compatibilidades vehiculares generadas sin evidencia de fuente web verificable (Groq no tiene búsqueda web activa).';
        }

        $rawSources = is_array($raw['sources'] ?? null) ? $raw['sources'] : [];
        if (count($rawSources) > 0) {
            $warnings[] = 'Se descartaron referencias/URLs generadas por Groq para evitar fuentes inventadas.';
        }

        $missingInfo = is_array($raw['missing_info'] ?? null)
            ? array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $raw['missing_info'])))
            : [];

        $contradictions = is_array($raw['contradictions'] ?? null)
            ? array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $raw['contradictions'])))
            : [];

        $photoQueries = is_array($raw['photo_search_queries'] ?? null)
            ? array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $raw['photo_search_queries'])))
            : [];

        $clean = [
            'commercial_title' => isset($raw['commercial_title']) && is_string($raw['commercial_title'])
                ? mb_substr(trim($raw['commercial_title']), 0, 120)
                : null,
            'commercial_description' => isset($raw['commercial_description']) && is_string($raw['commercial_description'])
                ? mb_substr(trim($raw['commercial_description']), 0, 5000)
                : null,
            'part_type' => isset($raw['part_type']) && is_string($raw['part_type']) ? trim($raw['part_type']) : null,
            'candidate_brand' => isset($raw['candidate_brand']) && is_string($raw['candidate_brand']) ? trim($raw['candidate_brand']) : null,
            'candidate_manufacturer' => isset($raw['candidate_manufacturer']) && is_string($raw['candidate_manufacturer']) ? trim($raw['candidate_manufacturer']) : null,
            'normalized_mpn' => isset($raw['normalized_mpn']) && is_string($raw['normalized_mpn']) ? trim($raw['normalized_mpn']) : null,
            'selected_category_id' => $selectedCat,
            'suggested_attributes' => is_array($raw['suggested_attributes'] ?? null) ? array_values($raw['suggested_attributes']) : [],
            'compatibilities' => [],
            'sources' => [],
            'missing_info' => $missingInfo,
            'contradictions' => $contradictions,
            'photo_search_queries' => array_slice($photoQueries, 0, 5),
            'needs_human_review' => true,
        ];

        return ['clean_payload' => $clean, 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $cleanPayload
     * @param  list<array<string, mixed>>  $candidateCategories
     * @param  list<string>  $warnings
     */
    private function storeProposalFromSanitizedOutput(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliDraft $draft,
        ?int $meliAccountId,
        int $accountScope,
        AutomotiveAiRun $run,
        array $cleanPayload,
        array $candidateCategories,
        string $contractVersion,
        User $actor,
        array $warnings = [],
    ): AutomotiveAiProposal {
        return AutopartesModel::transaction(function () use ($branch, $part, $draft, $meliAccountId, $accountScope, $run, $cleanPayload, $contractVersion, $actor, $warnings): AutomotiveAiProposal {
            $diff = [
                'commercial_title' => [
                    'original' => $part->description,
                    'current' => $draft->commercial_title,
                    'proposed' => $cleanPayload['commercial_title'] ?? null,
                    'source' => 'groq:'.$run->model,
                    'verification_status' => 'candidate',
                ],
                'commercial_description' => [
                    'original' => $part->description,
                    'current' => $draft->commercial_description,
                    'proposed' => $cleanPayload['commercial_description'] ?? null,
                    'source' => 'groq:'.$run->model,
                    'verification_status' => 'candidate',
                ],
                'candidate_brand' => [
                    'original' => $part->vendor_name,
                    'current' => $draft->candidate_brand,
                    'proposed' => $cleanPayload['candidate_brand'] ?? null,
                    'source' => 'groq:'.$run->model,
                    'verification_status' => 'candidate',
                ],
                'candidate_manufacturer' => [
                    'original' => null,
                    'current' => $draft->candidate_manufacturer,
                    'proposed' => $cleanPayload['candidate_manufacturer'] ?? null,
                    'source' => 'groq:'.$run->model,
                    'verification_status' => 'candidate',
                ],
                'commercial_mpn' => [
                    'original' => $part->manufacturer_part_number,
                    'current' => $draft->commercial_mpn,
                    'proposed' => $cleanPayload['normalized_mpn'] ?? null,
                    'source' => 'groq:'.$run->model,
                    'verification_status' => 'candidate',
                ],
                'meli_category_id' => [
                    'original' => null,
                    'current' => $draft->meli_category_id,
                    'proposed' => $cleanPayload['selected_category_id'] ?? null,
                    'source' => 'groq:'.$run->model,
                    'verification_status' => 'candidate',
                ],
            ];

            $proposal = AutomotiveAiProposal::create([
                'automotive_part_id' => $part->getKey(),
                'branch_id' => $branch->getKey(),
                'meli_account_id' => $meliAccountId,
                'meli_account_scope' => $accountScope,
                'source_type' => AutomotiveAiProposal::SOURCE_GROQ,
                'ai_run_id' => $run->getKey(),
                'contract_version' => $contractVersion,
                'base_draft_version' => (int) $draft->draft_version,
                'status' => AutomotiveAiProposal::STATUS_PENDING_REVIEW,
                'payload_json' => $cleanPayload,
                'diff_json' => $diff,
                'warnings_json' => $warnings,
                'created_by' => (int) $actor->getKey(),
            ]);

            $hasInsufficient = empty($cleanPayload['commercial_title']) && ! empty($cleanPayload['missing_info']);
            $draft->update([
                'ai_status' => $hasInsufficient
                    ? AutomotiveMeliDraft::AI_INSUFFICIENT_INFO
                    : AutomotiveMeliDraft::AI_NEEDS_REVIEW,
                'ai_contradictions_json' => $cleanPayload['contradictions'] ?? [],
                'ai_missing_info_json' => $cleanPayload['missing_info'] ?? [],
                'ai_photo_queries_json' => $cleanPayload['photo_search_queries'] ?? [],
                'ai_needs_human_review' => true,
                'last_error' => null,
            ]);

            return $proposal;
        });
    }
}
