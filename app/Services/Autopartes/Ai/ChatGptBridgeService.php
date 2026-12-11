<?php

namespace App\Services\Autopartes\Ai;

use App\Models\AutomotiveAiExportBatch;
use App\Models\AutomotiveAiProposal;
use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\User;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PASO 2.4: Puente gratuito semiautomático con ChatGPT Plus.
 *
 * - Exportación sanitizada (máx 5 autopartes): JSON, CSV/Excel y prompt listo para copiar.
 * - Importación estrictamente validada (JSON pegado, archivo JSON o CSV compatible con Excel).
 * - Genera propuestas con vista de diferencias y detección de ediciones concurrentes.
 * - Sin automatización web, sin cookies ni credenciales de ChatGPT.
 */
class ChatGptBridgeService
{
    public const CONTRACT_VERSION = '2.0';

    public const MAX_BATCH_ITEMS = 5;

    /**
     * @param  list<int>  $partIds
     * @return array{
     *     batch_token: string,
     *     contract_version: string,
     *     export_json: array<string, mixed>,
     *     export_csv: string,
     *     prompt: string
     * }
     */
    public function exportBatch(
        AutomotiveBranch $branch,
        array $partIds,
        ?int $meliAccountId,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $partIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            throw ValidationException::withMessages(['part_ids' => 'Seleccione al menos una autoparte para exportar a ChatGPT Plus.']);
        }
        if (count($cleanIds) > self::MAX_BATCH_ITEMS) {
            throw ValidationException::withMessages([
                'part_ids' => 'El puente con ChatGPT Plus permite exportar máximo '.self::MAX_BATCH_ITEMS.' autopartes por lote.',
            ]);
        }

        $accountScope = $meliAccountId ?? 0;
        $parts = AutomotivePart::query()->whereIn('id', $cleanIds)->get()->keyBy('id');
        if ($parts->count() !== count($cleanIds)) {
            throw ValidationException::withMessages(['part_ids' => 'Una o más autopartes seleccionadas no existen.']);
        }

        $drafts = AutomotiveMeliDraft::query()
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->whereIn('automotive_part_id', $cleanIds)
            ->get()
            ->keyBy('automotive_part_id');

        $batchToken = 'CGPT-'.strtoupper($branch->code).'-'.now()->format('YmdHis').'-'.Str::upper(Str::random(8));
        $partCodes = [];
        $draftVersions = [];
        $exportItems = [];

        foreach ($cleanIds as $id) {
            /** @var AutomotivePart $part */
            $part = $parts->get($id);
            /** @var ?AutomotiveMeliDraft $draft */
            $draft = $drafts->get($id);

            $partCodes[(string) $id] = (string) $part->code;
            $draftVersions[(string) $id] = (int) ($draft?->draft_version ?? 1);

            $publicData = AutomotiveAiPayloadSanitizer::buildPublicPayload(
                $part,
                $draft,
                is_array($draft?->candidate_categories_json) ? $draft->candidate_categories_json : [],
                is_array($draft?->missing_attributes_json) ? $draft->missing_attributes_json : []
            );

            $exportItems[] = array_merge([
                'automotive_part_id' => (int) $part->getKey(),
                'code' => (string) $part->code,
            ], $publicData);
        }

        AutomotiveAiExportBatch::create([
            'batch_token' => $batchToken,
            'branch_id' => $branch->getKey(),
            'meli_account_id' => $meliAccountId,
            'meli_account_scope' => $accountScope,
            'contract_version' => self::CONTRACT_VERSION,
            'part_ids_json' => $cleanIds,
            'part_codes_json' => $partCodes,
            'draft_versions_json' => $draftVersions,
            'created_by' => (int) $actor->getKey(),
            'expires_at' => now()->addDays(7),
        ]);

        $exportJson = [
            'contract_version' => self::CONTRACT_VERSION,
            'batch_token' => $batchToken,
            'branch_code' => (string) $branch->code,
            'meli_account_id' => $meliAccountId,
            'generated_at' => now()->toIso8601String(),
            'items' => $exportItems,
        ];

        return [
            'batch_token' => $batchToken,
            'contract_version' => self::CONTRACT_VERSION,
            'export_json' => $exportJson,
            'export_csv' => $this->buildSanitizedCsv($batchToken, $exportItems),
            'prompt' => $this->buildResearchPrompt($exportJson),
        ];
    }

    /**
     * Importa resultados desde JSON pegado o archivo JSON.
     *
     * @return array{batch_token: string, proposals: list<array<string, mixed>>}
     */
    public function importJson(
        AutomotiveBranch $branch,
        ?int $meliAccountId,
        string $rawJson,
        User $actor,
    ): array {
        $maxBytes = max(4096, (int) config('autopartes.meli.chatgpt_max_import_bytes', 262144));
        if (strlen($rawJson) > $maxBytes) {
            throw ValidationException::withMessages([
                'payload' => "El archivo o JSON excede el tamaño máximo permitido ({$maxBytes} bytes).",
            ]);
        }

        $decoded = json_decode($rawJson, true);
        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'payload' => 'El contenido proporcionado no es un JSON válido.',
            ]);
        }

        return $this->processStructuredImport($branch, $meliAccountId, $decoded, $actor);
    }

    /**
     * Importa resultados desde CSV compatible con Excel generado por el operador.
     *
     * @return array{batch_token: string, proposals: list<array<string, mixed>>}
     */
    public function importCsv(
        AutomotiveBranch $branch,
        ?int $meliAccountId,
        string $rawCsv,
        User $actor,
    ): array {
        $maxBytes = max(4096, (int) config('autopartes.meli.chatgpt_max_import_bytes', 262144));
        if (strlen($rawCsv) > $maxBytes) {
            throw ValidationException::withMessages([
                'payload' => "El archivo CSV excede el tamaño máximo permitido ({$maxBytes} bytes).",
            ]);
        }

        $cleanCsv = preg_replace('/^\xEF\xBB\xBF/', '', $rawCsv) ?? $rawCsv;
        $lines = preg_split('/\r\n|\r|\n/', trim($cleanCsv)) ?: [];
        if (count($lines) < 2) {
            throw ValidationException::withMessages([
                'payload' => 'El CSV debe incluir encabezados y al menos una fila de datos.',
            ]);
        }

        $headers = array_map(static fn ($h): string => trim((string) $h), str_getcsv($lines[0]));
        $items = [];
        $batchToken = null;

        for ($i = 1; $i < count($lines); $i++) {
            if (trim($lines[$i]) === '') {
                continue;
            }
            $cols = str_getcsv($lines[$i]);
            $row = [];
            foreach ($headers as $idx => $key) {
                $row[$key] = isset($cols[$idx]) ? trim((string) $cols[$idx]) : null;
            }
            $batchToken ??= $row['batch_token'] ?? null;
            $items[] = [
                'automotive_part_id' => isset($row['automotive_part_id']) ? (int) $row['automotive_part_id'] : 0,
                'code' => (string) ($row['code'] ?? ''),
                'verified_brand' => $row['verified_brand'] ?? null,
                'verified_manufacturer' => $row['verified_manufacturer'] ?? null,
                'commercial_title' => $row['commercial_title'] ?? null,
                'commercial_description' => $row['commercial_description'] ?? null,
                'normalized_mpn' => $row['normalized_mpn'] ?? null,
                'selected_category_id' => $row['selected_category_id'] ?? null,
                'sources' => ! empty($row['source_url']) ? [['url' => $row['source_url'], 'label' => 'CSV']] : [],
                'photo_candidates' => ! empty($row['photo_candidate_url']) ? [['url' => $row['photo_candidate_url'], 'label' => 'CSV']] : [],
                'missing_info' => ! empty($row['missing_info']) ? [$row['missing_info']] : [],
                'contradictions' => ! empty($row['contradictions']) ? [$row['contradictions']] : [],
            ];
        }

        return $this->processStructuredImport($branch, $meliAccountId, [
            'contract_version' => self::CONTRACT_VERSION,
            'batch_token' => $batchToken,
            'branch_code' => (string) $branch->code,
            'meli_account_id' => $meliAccountId,
            'items' => $items,
        ], $actor);
    }

    /**
     * @param  array<string, mixed>  $decoded
     * @return array{batch_token: string, proposals: list<array<string, mixed>>}
     */
    private function processStructuredImport(
        AutomotiveBranch $branch,
        ?int $meliAccountId,
        array $decoded,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();

        $contractVersion = (string) ($decoded['contract_version'] ?? '');
        if ($contractVersion !== self::CONTRACT_VERSION) {
            throw ValidationException::withMessages([
                'contract_version' => 'Versión de contrato inválida. Se requiere contract_version ['.self::CONTRACT_VERSION.'].',
            ]);
        }

        $batchToken = trim((string) ($decoded['batch_token'] ?? ''));
        if ($batchToken === '') {
            throw ValidationException::withMessages([
                'batch_token' => 'Falta batch_token para verificar la pertenencia al lote exportado.',
            ]);
        }

        $batch = AutomotiveAiExportBatch::query()->where('batch_token', $batchToken)->first();
        if (! $batch) {
            throw ValidationException::withMessages([
                'batch_token' => "El lote [{$batchToken}] no existe.",
            ]);
        }

        if ((int) $batch->branch_id !== (int) $branch->getKey()) {
            throw ValidationException::withMessages([
                'branch_code' => 'El lote pertenece a otra sucursal y no puede importarse en '.$branch->code.'.',
            ]);
        }

        $accountScope = $meliAccountId ?? 0;
        if ((int) $batch->meli_account_scope !== $accountScope) {
            throw ValidationException::withMessages([
                'meli_account_id' => 'El lote pertenece a otra cuenta de Mercado Libre y no puede importarse aquí.',
            ]);
        }

        $items = $decoded['items'] ?? null;
        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages([
                'items' => 'El contrato de importación debe contener un arreglo items con al menos 1 producto.',
            ]);
        }

        if (count($items) > self::MAX_BATCH_ITEMS) {
            throw ValidationException::withMessages([
                'items' => 'La importación supera el límite máximo de '.self::MAX_BATCH_ITEMS.' productos por lote.',
            ]);
        }

        $allowedPartIds = array_map('intval', (array) $batch->part_ids_json);
        $expectedCodes = (array) $batch->part_codes_json;
        $exportedVersions = (array) $batch->draft_versions_json;

        $seenIds = [];
        foreach ($items as $idx => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(["items.{$idx}" => 'Cada elemento de items debe ser un objeto JSON.']);
            }
            $partId = (int) ($item['automotive_part_id'] ?? 0);
            $code = trim((string) ($item['code'] ?? ''));

            if ($partId <= 0 || ! in_array($partId, $allowedPartIds, true)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.automotive_part_id" => "El automotive_part_id [{$partId}] no pertenece al lote [{$batchToken}].",
                ]);
            }

            if (in_array($partId, $seenIds, true)) {
                throw ValidationException::withMessages([
                    "items.{$idx}.automotive_part_id" => "Registro duplicado en la importación para automotive_part_id [{$partId}].",
                ]);
            }
            $seenIds[] = $partId;

            $expectedCode = (string) ($expectedCodes[(string) $partId] ?? '');
            if ($code === '' || strcasecmp($code, $expectedCode) !== 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.code" => "El código [{$code}] no coincide con el esperado [{$expectedCode}] para la autoparte [{$partId}].",
                ]);
            }
        }

        $parts = AutomotivePart::query()->whereIn('id', $seenIds)->get()->keyBy('id');

        $createdProposals = AutopartesModel::transaction(function () use ($branch, $meliAccountId, $accountScope, $batchToken, $items, $parts, $exportedVersions, $actor): array {
            $result = [];

            foreach ($items as $item) {
                $partId = (int) $item['automotive_part_id'];
                /** @var AutomotivePart $part */
                $part = $parts->get($partId);

                $draft = AutomotiveMeliDraft::query()->firstOrCreate(
                    [
                        'automotive_part_id' => $partId,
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

                $expectedVersion = (int) ($exportedVersions[(string) $partId] ?? 1);
                $isStale = (int) $draft->draft_version !== $expectedVersion;

                $warnings = [];
                if ($isStale) {
                    $warnings[] = "Conflicto concurrente: la ficha cambió después de la exportación (versión exportada {$expectedVersion}, versión actual {$draft->draft_version}). Se requiere nueva revisión antes de aplicar.";
                }

                $validSources = $this->sanitizeSources($item['sources'] ?? []);
                if (is_array($item['sources'] ?? null) && count($item['sources']) > count($validSources)) {
                    $warnings[] = 'Se descartaron URLs de fuentes con formato inválido o protocolo no permitido (solo http/https).';
                }

                $compatibilities = $this->sanitizeCompatibilities($item['compatibilities'] ?? [], $warnings);

                // PASO 2.7: Registrar candidatos de fotografías como pendientes sin descargar archivos
                $photoCandidates = $this->sanitizeSources($item['photo_candidates'] ?? []);
                foreach ($photoCandidates as $cand) {
                    AutomotiveMeliMediaCandidate::query()->firstOrCreate(
                        [
                            'automotive_part_id' => $partId,
                            'branch_id' => $branch->getKey(),
                            'meli_account_scope' => $accountScope,
                            'source_url' => $cand['url'],
                        ],
                        [
                            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_CHATGPT_CANDIDATE,
                            'source_label' => $cand['label'] ?: 'Candidato importado ChatGPT Plus',
                            'identity_note' => 'Pendiente de verificación humana (no descargado automáticamente).',
                            'review_status' => AutomotiveMeliMediaCandidate::STATUS_PENDING,
                            'created_by' => (int) $actor->getKey(),
                        ]
                    );
                }

                $sourceLabel = $validSources[0]['url'] ?? 'chatgpt_plus_import';
                $diff = [
                    'commercial_title' => [
                        'original' => $part->description,
                        'current' => $draft->commercial_title,
                        'proposed' => $this->nullableTrim($item['commercial_title'] ?? null, 120),
                        'source' => $sourceLabel,
                        'verification_status' => $validSources !== [] ? 'sourced_candidate' : 'unverified_candidate',
                    ],
                    'commercial_description' => [
                        'original' => $part->description,
                        'current' => $draft->commercial_description,
                        'proposed' => $this->nullableTrim($item['commercial_description'] ?? null, 5000),
                        'source' => $sourceLabel,
                        'verification_status' => $validSources !== [] ? 'sourced_candidate' : 'unverified_candidate',
                    ],
                    'candidate_brand' => [
                        'original' => $part->vendor_name,
                        'current' => $draft->candidate_brand,
                        'proposed' => $this->nullableTrim($item['verified_brand'] ?? ($item['candidate_brand'] ?? null), 120),
                        'source' => $sourceLabel,
                        'verification_status' => $validSources !== [] ? 'sourced_candidate' : 'unverified_candidate',
                    ],
                    'candidate_manufacturer' => [
                        'original' => null,
                        'current' => $draft->candidate_manufacturer,
                        'proposed' => $this->nullableTrim($item['verified_manufacturer'] ?? ($item['candidate_manufacturer'] ?? null), 120),
                        'source' => $sourceLabel,
                        'verification_status' => $validSources !== [] ? 'sourced_candidate' : 'unverified_candidate',
                    ],
                    'commercial_mpn' => [
                        'original' => $part->manufacturer_part_number,
                        'current' => $draft->commercial_mpn,
                        'proposed' => $this->nullableTrim($item['normalized_mpn'] ?? null, 120),
                        'source' => $sourceLabel,
                        'verification_status' => 'candidate',
                    ],
                ];

                $proposal = AutomotiveAiProposal::create([
                    'automotive_part_id' => $partId,
                    'branch_id' => $branch->getKey(),
                    'meli_account_id' => $meliAccountId,
                    'meli_account_scope' => $accountScope,
                    'source_type' => AutomotiveAiProposal::SOURCE_CHATGPT_IMPORT,
                    'batch_token' => $batchToken,
                    'contract_version' => self::CONTRACT_VERSION,
                    'base_draft_version' => $expectedVersion,
                    'status' => $isStale ? AutomotiveAiProposal::STATUS_STALE : AutomotiveAiProposal::STATUS_PENDING_REVIEW,
                    'payload_json' => [
                        'commercial_title' => $diff['commercial_title']['proposed'],
                        'commercial_description' => $diff['commercial_description']['proposed'],
                        'candidate_brand' => $diff['candidate_brand']['proposed'],
                        'candidate_manufacturer' => $diff['candidate_manufacturer']['proposed'],
                        'commercial_mpn' => $diff['commercial_mpn']['proposed'],
                        'attributes' => is_array($item['attributes'] ?? null) ? array_values($item['attributes']) : [],
                        'compatibilities' => $compatibilities,
                        'sources' => $validSources,
                        'photo_candidates' => $photoCandidates,
                        'missing_info' => is_array($item['missing_info'] ?? null) ? array_values($item['missing_info']) : [],
                        'contradictions' => is_array($item['contradictions'] ?? null) ? array_values($item['contradictions']) : [],
                    ],
                    'diff_json' => $diff,
                    'warnings_json' => $warnings,
                    'created_by' => (int) $actor->getKey(),
                ]);

                $draft->update([
                    'ai_status' => AutomotiveMeliDraft::AI_NEEDS_REVIEW,
                    'ai_sources_json' => $validSources,
                    'ai_needs_human_review' => true,
                ]);

                $result[] = [
                    'proposal_id' => (int) $proposal->id,
                    'automotive_part_id' => $partId,
                    'code' => (string) $part->code,
                    'status' => (string) $proposal->status,
                    'stale' => $isStale,
                    'warnings' => $warnings,
                ];
            }

            return $result;
        });

        return [
            'batch_token' => $batchToken,
            'proposals' => $createdProposals,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function buildSanitizedCsv(string $batchToken, array $items): string
    {
        $headers = [
            'batch_token', 'automotive_part_id', 'code', 'manufacturer_part_number',
            'original_description', 'candidate_brand', 'candidate_manufacturer',
            'documental_category', 'documental_subcategory', 'applicable_models',
        ];

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $headers);
        foreach ($items as $item) {
            fputcsv($fh, [
                $batchToken,
                $item['automotive_part_id'],
                $item['code'],
                $item['manufacturer_part_number'] ?? '',
                $item['original_description'] ?? '',
                $item['candidate_brand'] ?? '',
                $item['candidate_manufacturer'] ?? '',
                $item['documental_category'] ?? '',
                $item['documental_subcategory'] ?? '',
                $item['applicable_models'] ?? '',
            ]);
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        return (string) $csv;
    }

    /**
     * @param  array<string, mixed>  $exportJson
     */
    private function buildResearchPrompt(array $exportJson): string
    {
        $jsonBlock = json_encode($exportJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return <<<PROMPT
Investiga cada autoparte del siguiente lote por su número de parte exacto (manufacturer_part_number) usando fuentes oficiales de fabricantes o distribuidores reconocidos.

REGLAS OBLIGATORIAS:
1. NO inventes marcas, fabricantes, compatibilidades, códigos GTIN ni URLs.
2. Si no encuentras evidencia oficial verificable para algún dato, déjalo en null y descríbelo en "missing_info".
3. Reporta cualquier contradicción en "contradictions".
4. Conserva intactos "contract_version", "batch_token", "branch_code", "automotive_part_id" y "code".
5. Responde ÚNICAMENTE con un bloque JSON válido que cumpla exactamente el contrato v2.0:
{
  "contract_version": "2.0",
  "batch_token": "{$exportJson['batch_token']}",
  "branch_code": "{$exportJson['branch_code']}",
  "items": [
    {
      "automotive_part_id": 1,
      "code": "EJEMPLO",
      "verified_brand": null,
      "verified_manufacturer": null,
      "commercial_title": "Título en español máx 60 caracteres",
      "commercial_description": "Descripción técnica verificada en español",
      "normalized_mpn": "MPN exacto",
      "attributes": [{"id": "BRAND", "value": "..."}],
      "compatibilities": [{"vehicle": "Marca Modelo Año Motor", "source_url": "https://..."}],
      "sources": [{"url": "https://...", "label": "Catálogo fabricante"}],
      "photo_candidates": [{"url": "https://...", "label": "Imagen fabricante"}],
      "missing_info": [],
      "contradictions": []
    }
  ]
}

LOTE SANITIZADO A INVESTIGAR:
{$jsonBlock}
PROMPT;
    }

    /**
     * @return list<array{url: string, label: string}>
     */
    private function sanitizeSources(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach (array_slice($raw, 0, 10) as $entry) {
            $url = is_array($entry) ? trim((string) ($entry['url'] ?? '')) : trim((string) $entry);
            $label = is_array($entry) ? trim((string) ($entry['label'] ?? '')) : '';
            if ($url === '' || ! preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                continue;
            }
            $out[] = ['url' => mb_substr($url, 0, 1000), 'label' => mb_substr($label, 0, 160)];
        }

        return $out;
    }

    /**
     * @param  list<string>  $warnings
     * @return list<array{vehicle: string, source_url: string}>
     */
    private function sanitizeCompatibilities(mixed $raw, array &$warnings): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        $dropped = 0;
        foreach (array_slice($raw, 0, 50) as $entry) {
            if (! is_array($entry)) {
                $dropped++;

                continue;
            }
            $vehicle = trim((string) ($entry['vehicle'] ?? ''));
            $url = trim((string) ($entry['source_url'] ?? ''));
            if ($vehicle === '' || ! preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
                $dropped++;

                continue;
            }
            $out[] = ['vehicle' => mb_substr($vehicle, 0, 200), 'source_url' => mb_substr($url, 0, 1000)];
        }

        if ($dropped > 0) {
            $warnings[] = "Se descartaron {$dropped} compatibilidad(es) vehiculares sin URL de fuente válida.";
        }

        return $out;
    }

    private function nullableTrim(mixed $value, int $maxLength): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $maxLength);
    }
}
