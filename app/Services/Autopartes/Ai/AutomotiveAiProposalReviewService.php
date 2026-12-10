<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Services\Autopartes\Meli\AutomotiveMeliCommercialValidator;
use App\Services\Autopartes\Meli\GtinValidator;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Validation\ValidationException;

/**
 * P1-01, P1-02 & P1-05: Revisión y aplicación controlada de propuestas IA/ChatGPT Plus.
 *
 * - P1-01: Revalida acceso a meli_account_scope / meli_account_id en cada revisión.
 * - P1-02: Soporta aplicación de marca/fabricante verificados (con evidencia comprobada),
 *   atributos técnicos, compatibilidades, GTIN validado, contradicciones e información faltante.
 *   Nunca marca como verificado solo porque ChatGPT proporcionó una URL.
 * - P1-05: Regenera diferencias contra la versión actual y exige reviewed_draft_version exacta
 *   dentro de transacción con lockForUpdate(); idempotente ante reenvíos.
 */
class AutomotiveAiProposalReviewService
{
    /** @var list<string> */
    public const APPLYABLE_FIELDS = [
        'commercial_title',
        'commercial_description',
        'candidate_brand',
        'candidate_manufacturer',
        'verified_brand',
        'verified_manufacturer',
        'commercial_mpn',
        'universal_code',
        'meli_category_id',
        'attributes_json',
        'compatibilities_json',
        'ai_missing_info_json',
        'ai_contradictions_json',
    ];

    /** Niveles de evidencia permitidos por campo (P1-02). */
    public const EVIDENCE_LEVELS = [
        'documental',
        'candidate_source',
        'verified_evidence',
        'human_approved',
    ];

    public function __construct(
        private readonly AutomotiveMeliCommercialValidator $commercialValidator,
        private readonly MeliAccountAccessService $accountAccess,
    ) {}

    /**
     * Regenera las diferencias de una propuesta contra la versión actual del borrador (P1-05).
     *
     * @return array{draft_version: int, stale: bool, diff: array<string, mixed>}
     */
    public function refreshDiff(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveAiProposal $proposal,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertScopeConsistencyAndAccess($branch, $part, $proposal, $actor);

        $draft = AutomotiveMeliDraft::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', (int) $proposal->meli_account_scope)
            ->firstOrFail();

        $freshDiff = $this->buildFreshDiff($part, $draft, $proposal);
        $isStale = (int) $draft->draft_version !== (int) $proposal->base_draft_version;

        $proposal->update([
            'diff_json' => $freshDiff,
            'status' => $isStale && $proposal->status === AutomotiveAiProposal::STATUS_PENDING_REVIEW
                ? AutomotiveAiProposal::STATUS_STALE
                : $proposal->status,
        ]);

        return [
            'draft_version' => (int) $draft->draft_version,
            'stale' => $isStale,
            'diff' => $freshDiff,
        ];
    }

    /**
     * @param  list<string>  $approvedFields
     * @param  list<string>  $rejectedFields
     * @param  array<string, array{level?: string, note?: string}>  $fieldEvidences
     * @return array{
     *     proposal: AutomotiveAiProposal,
     *     draft: AutomotiveMeliDraft,
     *     applied_fields: list<string>,
     *     skipped_approved_fields: list<string>,
     *     idempotent: bool
     * }
     */
    public function review(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveAiProposal $proposal,
        array $approvedFields,
        array $rejectedFields,
        bool $confirmStaleOverride,
        User $actor,
        ?int $reviewedDraftVersion = null,
        array $fieldEvidences = [],
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertScopeConsistencyAndAccess($branch, $part, $proposal, $actor);

        return AutopartesModel::transaction(function () use ($branch, $part, $proposal, $approvedFields, $rejectedFields, $confirmStaleOverride, $actor, $reviewedDraftVersion, $fieldEvidences): array {
            $lockedProposal = AutomotiveAiProposal::query()->lockForUpdate()->findOrFail($proposal->getKey());
            $draft = AutomotiveMeliDraft::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', (int) $lockedProposal->meli_account_scope)
                ->lockForUpdate()
                ->firstOrFail();

            // P1-01: Consistencia borrador vs propuesta
            if ((int) ($draft->meli_account_id ?? 0) !== (int) ($lockedProposal->meli_account_id ?? 0)) {
                abort(403, 'Inconsistencia entre la cuenta Mercado Libre de la propuesta y del borrador.');
            }

            // P1-05: Idempotencia si la propuesta ya fue cerrada anteriormente
            if (in_array($lockedProposal->status, [
                AutomotiveAiProposal::STATUS_APPLIED,
                AutomotiveAiProposal::STATUS_PARTIALLY_APPLIED,
                AutomotiveAiProposal::STATUS_REJECTED,
            ], true)) {
                return [
                    'proposal' => $lockedProposal,
                    'draft' => $draft,
                    'applied_fields' => is_array($lockedProposal->applied_fields_json) ? $lockedProposal->applied_fields_json : [],
                    'skipped_approved_fields' => [],
                    'idempotent' => true,
                ];
            }

            $currentVersion = (int) $draft->draft_version;
            $isStale = $lockedProposal->status === AutomotiveAiProposal::STATUS_STALE
                || $currentVersion !== (int) $lockedProposal->base_draft_version;

            // P1-05: No basta confirm_stale_override=true; cuando está stale exige reviewed_draft_version exacta
            if ($isStale) {
                $freshDiff = $this->buildFreshDiff($part, $draft, $lockedProposal);
                $lockedProposal->diff_json = $freshDiff;
                $lockedProposal->status = AutomotiveAiProposal::STATUS_STALE;
                $lockedProposal->save();

                if (! $confirmStaleOverride || $reviewedDraftVersion === null || $reviewedDraftVersion !== $currentVersion) {
                    throw ValidationException::withMessages([
                        'reviewed_draft_version' => "La ficha cambió (versión actual v{$currentVersion}). Regenere las diferencias y confirme explícitamente contra reviewed_draft_version={$currentVersion}.",
                    ]);
                }
            } elseif ($reviewedDraftVersion !== null && $reviewedDraftVersion !== $currentVersion) {
                throw ValidationException::withMessages([
                    'reviewed_draft_version' => "Conflicto de edición concurrente: versión esperada v{$reviewedDraftVersion}, versión actual v{$currentVersion}.",
                ]);
            }

            $existingApprovedFields = is_array($draft->approved_fields_json) ? $draft->approved_fields_json : [];
            $existingEvidences = is_array($draft->field_evidences_json) ? $draft->field_evidences_json : [];
            $diff = is_array($lockedProposal->diff_json) ? $lockedProposal->diff_json : [];
            $payload = is_array($lockedProposal->payload_json) ? $lockedProposal->payload_json : [];

            $applied = [];
            $skippedApproved = [];

            foreach ($approvedFields as $field) {
                if (! in_array($field, self::APPLYABLE_FIELDS, true)) {
                    continue;
                }

                // Protección estricta: nunca sobrescribir campos previamente aprobados ni fichas ya aprobadas.
                if (in_array($field, $existingApprovedFields, true) || $draft->approved_at !== null) {
                    $skippedApproved[] = $field;

                    continue;
                }

                $proposedValue = $diff[$field]['proposed'] ?? ($payload[$field] ?? null);
                if ($proposedValue === null || $proposedValue === '' || $proposedValue === []) {
                    continue;
                }

                // P1-02: verified_brand / verified_manufacturer exigen nivel de evidencia verified_evidence o human_approved
                $evLevel = (string) ($fieldEvidences[$field]['level'] ?? 'human_approved');
                if (! in_array($evLevel, self::EVIDENCE_LEVELS, true)) {
                    $evLevel = 'candidate_source';
                }

                if (in_array($field, ['verified_brand', 'verified_manufacturer'], true)
                    && ! in_array($evLevel, ['verified_evidence', 'human_approved'], true)) {
                    throw ValidationException::withMessages([
                        $field => 'No se puede marcar marca/fabricante como verificado sin evidencia comprobada o aprobación humana explícita.',
                    ]);
                }

                if ($field === 'universal_code') {
                    $gtinCheck = GtinValidator::inspect((string) $proposedValue, $part->code, $draft->commercial_mpn ?: $part->manufacturer_part_number);
                    if (! $gtinCheck['is_valid_gtin']) {
                        throw ValidationException::withMessages([
                            'universal_code' => $gtinCheck['error'] ?? 'Código universal GTIN inválido en propuesta.',
                        ]);
                    }
                    $draft->universal_code = $gtinCheck['normalized'];
                    $draft->gtin_type = $gtinCheck['type'];
                    $draft->gtin_verified = in_array($evLevel, ['verified_evidence', 'human_approved'], true);
                } else {
                    $draft->{$field} = $proposedValue;
                }

                $existingEvidences[$field] = [
                    'level' => $evLevel,
                    'source' => $diff[$field]['source'] ?? $lockedProposal->source_type,
                    'note' => trim((string) ($fieldEvidences[$field]['note'] ?? '')),
                    'reviewed_by' => (int) $actor->getKey(),
                    'reviewed_at' => now()->toIso8601String(),
                ];
                $applied[] = $field;
            }

            if ($applied !== []) {
                $draft->approved_fields_json = array_values(array_unique(array_merge($existingApprovedFields, $applied)));
                $draft->field_evidences_json = $existingEvidences;
                $draft->draft_version = $currentVersion + 1;
                $draft->ai_status = AutomotiveMeliDraft::AI_PREPARED;
                $draft->commercial_status = AutomotiveMeliDraft::COMMERCIAL_IN_REVIEW;
                $draft->approved_by = null;
                $draft->approved_at = null;
                $draft->ai_needs_human_review = true;
                $draft->updated_by = (int) $actor->getKey();

                $eval = $this->commercialValidator->evaluate($branch, $part, $draft, $draft->meli_account_id, $actor);
                $draft->approval_status = $eval['approval_status'];
                $draft->save();
            }

            $allRejected = $applied === [] && $rejectedFields !== [];
            $lockedProposal->status = match (true) {
                $allRejected => AutomotiveAiProposal::STATUS_REJECTED,
                $applied !== [] && $rejectedFields !== [] => AutomotiveAiProposal::STATUS_PARTIALLY_APPLIED,
                $applied !== [] => AutomotiveAiProposal::STATUS_APPLIED,
                default => $lockedProposal->status,
            };
            $lockedProposal->applied_fields_json = $applied;
            $lockedProposal->reviewed_by = (int) $actor->getKey();
            $lockedProposal->reviewed_at = now();
            $lockedProposal->save();

            return [
                'proposal' => $lockedProposal->fresh(),
                'draft' => $draft->fresh(),
                'applied_fields' => $applied,
                'skipped_approved_fields' => $skippedApproved,
                'idempotent' => false,
            ];
        });
    }

    /**
     * P1-02: Flujo explícito y auditado para resolver una contradicción técnica del borrador.
     */
    public function resolveContradiction(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?int $meliAccountId,
        int $contradictionIndex,
        string $resolutionNote,
        User $actor,
    ): AutomotiveMeliDraft {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ($meliAccountId !== null && $meliAccountId > 0 && ! $this->accountAccess->hasAccess($actor, $meliAccountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        $note = trim($resolutionNote);
        if (mb_strlen($note) < 5) {
            throw ValidationException::withMessages([
                'resolution_note' => 'Indique una justificación verificable (mínimo 5 caracteres) para resolver la contradicción.',
            ]);
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $meliAccountId, $contradictionIndex, $note, $actor): AutomotiveMeliDraft {
            $draft = AutomotiveMeliDraft::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', $meliAccountId ?? 0)
                ->lockForUpdate()
                ->firstOrFail();

            $contradictions = is_array($draft->ai_contradictions_json) ? array_values($draft->ai_contradictions_json) : [];
            if (! array_key_exists($contradictionIndex, $contradictions)) {
                throw ValidationException::withMessages(['contradiction_index' => 'Contradicción no encontrada.']);
            }

            $resolvedItem = $contradictions[$contradictionIndex];
            unset($contradictions[$contradictionIndex]);

            $resolvedLog = is_array($draft->resolved_contradictions_json) ? $draft->resolved_contradictions_json : [];
            $resolvedLog[] = [
                'contradiction' => $resolvedItem,
                'resolution_note' => $note,
                'resolved_by' => (int) $actor->getKey(),
                'resolved_at' => now()->toIso8601String(),
            ];

            $draft->ai_contradictions_json = array_values($contradictions);
            $draft->resolved_contradictions_json = $resolvedLog;
            $draft->draft_version = ((int) $draft->draft_version) + 1;
            $draft->updated_by = (int) $actor->getKey();

            $eval = $this->commercialValidator->evaluate($branch, $part, $draft, $meliAccountId, $actor);
            $draft->approval_status = $eval['approval_status'];
            $draft->save();

            return $draft->fresh();
        });
    }

    private function assertScopeConsistencyAndAccess(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveAiProposal $proposal,
        User $actor,
    ): void {
        if ((int) $proposal->branch_id !== (int) $branch->getKey() || (int) $proposal->automotive_part_id !== (int) $part->getKey()) {
            abort(404, 'La propuesta no corresponde a esta autoparte o sucursal.');
        }

        // P1-01: Revalidar autorización sobre la cuenta ML asociada a la propuesta
        $scopeAccountId = (int) $proposal->meli_account_scope;
        $explicitAccountId = (int) ($proposal->meli_account_id ?? 0);

        if ($scopeAccountId > 0 && $explicitAccountId > 0 && $scopeAccountId !== $explicitAccountId) {
            abort(403, 'Inconsistencia de cuenta Mercado Libre en la propuesta.');
        }

        $accountId = $explicitAccountId > 0 ? $explicitAccountId : $scopeAccountId;
        if ($accountId > 0 && ! $this->accountAccess->hasAccess($actor, $accountId)) {
            abort(403, 'Acceso revocado o no autorizado para la cuenta de Mercado Libre de esta propuesta.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFreshDiff(AutomotivePart $part, AutomotiveMeliDraft $draft, AutomotiveAiProposal $proposal): array
    {
        $existing = is_array($proposal->diff_json) ? $proposal->diff_json : [];
        $payload = is_array($proposal->payload_json) ? $proposal->payload_json : [];

        $currentMap = [
            'commercial_title' => $draft->commercial_title,
            'commercial_description' => $draft->commercial_description,
            'candidate_brand' => $draft->candidate_brand,
            'candidate_manufacturer' => $draft->candidate_manufacturer,
            'verified_brand' => $draft->verified_brand,
            'verified_manufacturer' => $draft->verified_manufacturer,
            'commercial_mpn' => $draft->commercial_mpn,
            'universal_code' => $draft->universal_code,
            'meli_category_id' => $draft->meli_category_id,
            'attributes_json' => $draft->attributes_json,
            'compatibilities_json' => $draft->compatibilities_json,
        ];

        $out = [];
        foreach ($existing as $key => $row) {
            if (! is_array($row)) {
                continue;
            }
            $row['current'] = $currentMap[$key] ?? ($row['current'] ?? null);
            $out[$key] = $row;
        }

        foreach (['attributes_json' => 'attributes', 'compatibilities_json' => 'compatibilities'] as $draftKey => $payloadKey) {
            if (! isset($out[$draftKey]) && ! empty($payload[$payloadKey])) {
                $out[$draftKey] = [
                    'original' => null,
                    'current' => $currentMap[$draftKey] ?? null,
                    'proposed' => $payload[$payloadKey],
                    'source' => $proposal->source_type,
                    'verification_status' => 'candidate_source',
                ];
            }
        }

        return $out;
    }
}
