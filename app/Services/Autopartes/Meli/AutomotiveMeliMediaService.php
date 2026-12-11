<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * PASO 3.1, 3.2, 3.6 & 3.8: Gestor exclusivo de fotografías de Autopartes Mercado Libre.
 *
 * - Prioridad A: Catálogo oficial ML con comprobación de coincidencia exacta (MPN / GTIN).
 * - Prioridad B: Referencias de fabricantes (CSV/Excel/PIES + URLs ChatGPT Bridge) con anti-SSRF.
 * - Prioridad C: Búsqueda asistida gratuita en navegador (enlaces de búsqueda, nunca scraping).
 * - Carga a Mercado Libre (POST /pictures/items/upload) en memoria / temporal efímero sin almacenamiento permanente en Plesk.
 * - Actualiza media_count y media_status estrictamente desde registros reales en BD.
 */
class AutomotiveMeliMediaService
{
    private const ML_PICTURES_UPLOAD_URL = 'https://api.mercadolibre.com/pictures/items/upload';

    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliAccountAccessService $accountAccess,
        private readonly ExternalImageSecurityService $security,
        private readonly AutomotiveMeliCommercialValidator $commercialValidator,
    ) {}

    /**
     * PASO 3.2: Búsqueda escalonada (Prioridad A catálogo ML + Prioridad C enlaces de búsqueda asistida).
     *
     * @return array{
     *     part_id: int,
     *     code: string,
     *     exact_matches: int,
     *     unconfirmed_matches: int,
     *     assisted_search_links: list<array{label: string, url: string, mode: string}>
     * }
     */
    public function searchCandidatesForPart(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?MeliAccount $account,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $accountScope = 0;
        if ($account !== null) {
            if (! $this->accountAccess->hasAccess($actor, $account)) {
                abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
            }
            $accountScope = (int) $account->getKey();
        }

        $draft = AutomotiveMeliDraft::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->first();

        $mpn = trim((string) ($draft?->commercial_mpn ?: $part->manufacturer_part_number ?: ''));
        $verifiedBrand = trim((string) ($draft?->verified_brand ?: ''));
        $brandOrCandidate = $verifiedBrand !== '' ? $verifiedBrand : trim((string) ($draft?->candidate_brand ?: ''));
        $verifiedGtin = ($draft?->gtin_verified && filled($draft->universal_code)) ? trim((string) $draft->universal_code) : '';

        $exactCount = 0;
        $unconfirmedCount = 0;

        // Prioridad A: Catálogo oficial Mercado Libre (solo GET; bloqueado si AUTOPARTES_BLOCK_EXTERNAL_CHANNELS=true)
        if ($account !== null && ($mpn !== '' || $verifiedGtin !== '') && ! (bool) config('autopartes.block_external_channels', false)) {
            $query = trim(implode(' ', array_filter([$brandOrCandidate, $mpn !== '' ? $mpn : $verifiedGtin])));
            $catalogItems = $this->queryMeliCatalogProducts($account, $query);

            AutopartesModel::transaction(function () use ($branch, $part, $account, $accountScope, $catalogItems, $verifiedBrand, $mpn, $verifiedGtin, $actor, &$exactCount, &$unconfirmedCount): void {
                foreach ($catalogItems as $item) {
                    $picUrl = $item['picture_url'] ?? null;
                    if (! is_string($picUrl) || $picUrl === '') {
                        continue;
                    }

                    $isExact = $this->isExactCatalogMatch($item, $verifiedBrand, $mpn, $verifiedGtin);
                    if ($isExact) {
                        $exactCount++;
                    } else {
                        $unconfirmedCount++;
                    }

                    // P1-03: Un resultado del catálogo NO otorga autorización automática de derechos;
                    // siempre requiere revisión humana antes de aprobar.
                    $candidate = AutomotiveMeliMediaCandidate::query()->firstOrCreate(
                        [
                            'automotive_part_id' => $part->getKey(),
                            'branch_id' => $branch->getKey(),
                            'meli_account_scope' => $accountScope,
                            'source_url' => $picUrl,
                        ],
                        [
                            'meli_account_id' => (int) $account->getKey(),
                            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_MELI_CATALOG,
                            'source_label' => 'Catálogo ML '.($item['id'] ?? ''),
                            'identity_note' => $isExact
                                ? 'Coincidencia de marca+MPN o GTIN verificado en catálogo oficial ML (requiere revisión humana).'
                                : 'Coincidencia insuficiente (solo título o MPN sin marca verificada): identidad NO confirmada.',
                            'authorization_status' => AutomotiveMeliMediaCandidate::AUTH_PENDING,
                            'review_status' => AutomotiveMeliMediaCandidate::STATUS_PENDING,
                            'approval_status' => $isExact
                                ? AutomotiveMeliMediaCandidate::APPROVAL_CANDIDATES_FOUND
                                : AutomotiveMeliMediaCandidate::APPROVAL_IDENTITY_UNCONFIRMED,
                            'created_by' => (int) $actor->getKey(),
                        ]
                    );
                    $candidate->appendAudit('catalog_search_discovered', (int) $actor->getKey(), ['exact_match' => $isExact]);
                    $candidate->save();
                }
            });
        }

        // Prioridad C: Enlaces de búsqueda manual asistida gratuita (diferenciada de búsqueda automática)
        $assistedLinks = $this->buildAssistedSearchLinks($brandOrCandidate, $mpn, (string) ($part->description ?? ''));

        return [
            'part_id' => (int) $part->getKey(),
            'code' => (string) $part->code,
            'exact_matches' => $exactCount,
            'unconfirmed_matches' => $unconfirmedCount,
            'assisted_search_links' => $assistedLinks,
        ];
    }

    /**
     * PASO 3.2 Prioridad B: Importación de referencias fotográficas desde CSV/Excel/PIES de fabricantes.
     *
     * @return array{imported: int, rejected: list<array{row: int, reason: string}>}
     */
    public function importManufacturerReferencesCsv(
        AutomotiveBranch $branch,
        ?int $meliAccountId,
        string $rawCsv,
        User $actor,
        ?callable $dnsResolver = null,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ($meliAccountId !== null && $meliAccountId > 0 && ! $this->accountAccess->hasAccess($actor, $meliAccountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        $clean = preg_replace('/^\xEF\xBB\xBF/', '', $rawCsv) ?? $rawCsv;
        $lines = preg_split('/\r\n|\r|\n/', trim($clean)) ?: [];
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['csv' => 'El archivo de referencias de fabricantes debe tener encabezados y al menos una fila.']);
        }

        $headers = array_map(static fn ($h): string => strtolower(trim((string) $h)), str_getcsv($lines[0]));
        $accountScope = $meliAccountId ?? 0;
        $imported = 0;
        $rejected = [];

        for ($i = 1; $i < count($lines); $i++) {
            if (trim($lines[$i]) === '') {
                continue;
            }
            $cols = str_getcsv($lines[$i]);
            $row = [];
            foreach ($headers as $idx => $key) {
                $row[$key] = isset($cols[$idx]) ? trim((string) $cols[$idx]) : '';
            }

            $mpn = $row['mpn'] ?? ($row['part_number'] ?? '');
            $brand = $row['brand'] ?? ($row['marca'] ?? '');
            $url = $row['url'] ?? '';
            $source = $row['source'] ?? ($row['fuente'] ?? 'Fabricante');
            $auth = strtolower($row['authorization'] ?? ($row['autorizacion'] ?? 'pending'));
            $authStatus = $auth === 'authorized' || $auth === 'autorizada'
                ? AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
                : AutomotiveMeliMediaCandidate::AUTH_PENDING;

            if ($mpn === '' || $url === '') {
                $rejected[] = ['row' => $i + 1, 'reason' => 'Falta MPN o URL.'];

                continue;
            }

            $part = AutomotivePart::query()
                ->whereRaw('UPPER(TRIM(manufacturer_part_number)) = ?', [mb_strtoupper($mpn)])
                ->first();
            if (! $part) {
                $rejected[] = ['row' => $i + 1, 'reason' => "MPN [{$mpn}] no encontrado en catálogo local."];

                continue;
            }

            try {
                $this->security->validateExternalUrl($url, $dnsResolver);
            } catch (ValidationException $e) {
                $rejected[] = ['row' => $i + 1, 'reason' => implode(' ', $e->validator->errors()->all())];

                continue;
            }

            $candidate = AutomotiveMeliMediaCandidate::query()->firstOrCreate(
                [
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_scope' => $accountScope,
                    'source_url' => $url,
                ],
                [
                    'meli_account_id' => $meliAccountId,
                    'source_type' => AutomotiveMeliMediaCandidate::SOURCE_MANUFACTURER_FILE,
                    'source_label' => trim("{$brand} · {$source}"),
                    'identity_note' => "Importado desde archivo de fabricante (MPN {$mpn}).",
                    'authorization_status' => $authStatus,
                    'rights_evidence' => $authStatus === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED ? "Autorizado en archivo de fabricante ({$source})" : null,
                    'review_status' => AutomotiveMeliMediaCandidate::STATUS_PENDING,
                    'approval_status' => $authStatus === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
                        ? AutomotiveMeliMediaCandidate::APPROVAL_PENDING_REVIEW
                        : AutomotiveMeliMediaCandidate::APPROVAL_RIGHTS_PENDING,
                    'created_by' => (int) $actor->getKey(),
                ]
            );
            $candidate->appendAudit('manufacturer_reference_imported', (int) $actor->getKey(), ['brand' => $brand, 'source' => $source]);
            $candidate->save();
            $imported++;
        }

        return ['imported' => $imported, 'rejected' => $rejected];
    }

    /**
     * Registra una URL manual validada contra SSRF (sin descargar todavía).
     */
    public function registerManualUrl(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?int $meliAccountId,
        string $url,
        string $sourceLabel,
        string $authorizationStatus,
        ?string $rightsEvidence,
        User $actor,
        ?callable $dnsResolver = null,
    ): AutomotiveMeliMediaCandidate {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ($meliAccountId !== null && $meliAccountId > 0 && ! $this->accountAccess->hasAccess($actor, $meliAccountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        $validated = $this->security->validateExternalUrl($url, $dnsResolver);
        $auth = $authorizationStatus === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
            ? AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
            : AutomotiveMeliMediaCandidate::AUTH_PENDING;

        $candidate = AutomotiveMeliMediaCandidate::query()->create([
            'automotive_part_id' => $part->getKey(),
            'branch_id' => $branch->getKey(),
            'meli_account_id' => $meliAccountId,
            'meli_account_scope' => $meliAccountId ?? 0,
            'source_type' => AutomotiveMeliMediaCandidate::SOURCE_MANUAL_URL,
            'source_label' => trim($sourceLabel) ?: $validated['host'],
            'source_url' => $validated['url'],
            'authorization_status' => $auth,
            'rights_evidence' => $rightsEvidence !== null ? trim($rightsEvidence) : null,
            'review_status' => AutomotiveMeliMediaCandidate::STATUS_PENDING,
            'approval_status' => $auth === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
                ? AutomotiveMeliMediaCandidate::APPROVAL_PENDING_REVIEW
                : AutomotiveMeliMediaCandidate::APPROVAL_RIGHTS_PENDING,
            'created_by' => (int) $actor->getKey(),
        ]);
        $candidate->appendAudit('manual_url_registered', (int) $actor->getKey());
        $candidate->save();

        return $candidate->fresh();
    }

    /**
     * PASO 3.6: Carga directa a Mercado Libre (`POST /pictures/items/upload`) desde binario en memoria
     * (cámara móvil / portapapeles / archivo) o desde candidato externo autorizado, sin guardar originales en Plesk.
     *
     * @param  array{source_type?: string, shot_type?: string, source_label?: string, authorization_status?: string, rights_evidence?: ?string}  $meta
     */
    public function uploadToMercadoLibre(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        MeliAccount $account,
        User $actor,
        ?AutomotiveMeliMediaCandidate $candidate = null,
        ?string $rawBytes = null,
        array $meta = [],
        ?callable $dnsResolver = null,
    ): AutomotiveMeliMediaCandidate {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        if ((bool) config('autopartes.block_external_channels', false)
            || ! (bool) config('autopartes.meli.media_upload_enabled', false)) {
            abort(403, 'La carga real de fotografías a Mercado Libre está deshabilitada por bandera de seguridad.');
        }

        $accountScope = (int) $account->getKey();

        // P0-01: Validar candidate_id SIEMPRE ANTES de procesar archivos o URLs externas.
        if ($candidate !== null) {
            if ((int) $candidate->branch_id !== (int) $branch->getKey() || (int) $candidate->automotive_part_id !== (int) $part->getKey()) {
                abort(404, 'El candidato de fotografía no pertenece a esta sucursal o autoparte.');
            }
            if ((int) $candidate->meli_account_scope !== $accountScope && (int) $candidate->meli_account_scope !== 0) {
                abort(403, 'No se permite reutilizar candidatos de otra cuenta de Mercado Libre.');
            }
            if ($rawBytes !== null && in_array($candidate->approval_status, [
                AutomotiveMeliMediaCandidate::APPROVAL_APPROVED,
                AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED,
            ], true)) {
                throw ValidationException::withMessages([
                    'candidate_id' => 'No está permitido sustituir el archivo de una fotografía previamente aprobada o cargada.',
                ]);
            }
        }

        $bytes = null;
        $inspected = null;

        if ($rawBytes !== null) {
            $inspected = $this->security->inspectImageBytes($rawBytes);
            $bytes = $rawBytes;
        } elseif ($candidate !== null && filled($candidate->source_url)) {
            if (! (bool) config('autopartes.meli.media_external_fetch_enabled', false)) {
                abort(403, 'La descarga de fuentes externas autorizadas está deshabilitada por configuración.');
            }
            if ($candidate->authorization_status !== AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED) {
                throw ValidationException::withMessages([
                    'authorization_status' => 'No se puede cargar una fotografía con derechos de uso pendientes o denegados.',
                ]);
            }
            $fetched = $this->security->fetchAndValidateImage((string) $candidate->source_url, $dnsResolver);
            $bytes = $fetched['bytes'];
            $inspected = $fetched;
        } else {
            throw ValidationException::withMessages(['file' => 'Proporcione una imagen o un candidato autorizado para cargar.']);
        }

        // Detección de duplicados por SHA-256 en la misma autoparte/sucursal/cuenta
        $duplicate = AutomotiveMeliMediaCandidate::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->where('sha256', $inspected['sha256'])
            ->where('approval_status', AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED)
            ->when($candidate !== null, static fn ($q) => $q->whereKeyNot($candidate->getKey()))
            ->first();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'file' => "Imagen duplicada detectada (SHA-256 ya cargado con picture_id {$duplicate->picture_id}).",
            ]);
        }

        // Uso opcional de temporal efímero estrictamente acotado, SIEMPRE eliminado en finally
        $tmpPath = null;
        try {
            $tmpPath = tempnam(sys_get_temp_dir(), 'ap_meli_img_');
            if ($tmpPath !== false) {
                file_put_contents($tmpPath, $bytes);
            }

            $filename = $part->code.'_'.substr($inspected['sha256'], 0, 8).'.jpg';

            // P1-05: Adaptador multipart multicuenta con refresh automático de token en HTTP 401
            $this->apiClient->ensureFreshAccessToken($account, false);
            $response = Http::withToken((string) $account->access_token)
                ->acceptJson()
                ->timeout(30)
                ->attach('file', $bytes, $filename)
                ->post(self::ML_PICTURES_UPLOAD_URL);

            if ($response->status() === 401) {
                $this->apiClient->ensureFreshAccessToken($account, true);
                $response = Http::withToken((string) $account->access_token)
                    ->acceptJson()
                    ->timeout(30)
                    ->attach('file', $bytes, $filename)
                    ->post(self::ML_PICTURES_UPLOAD_URL);
            }

            if ($response->status() === 429) {
                $this->recordUploadError($candidate, 'HTTP 429: Límite de tasa de Mercado Libre alcanzado al cargar fotografía.', $actor);
                throw ValidationException::withMessages(['upload' => 'HTTP 429: Mercado Libre limitó temporalmente la carga de fotografías.']);
            }

            if (! $response->successful()) {
                $err = "Error HTTP {$response->status()} al cargar fotografía a Mercado Libre.";
                $this->recordUploadError($candidate, $err, $actor);
                throw ValidationException::withMessages(['upload' => $err]);
            }

            $mlId = trim((string) ($response->json('id') ?? ''));
            $secureUrl = trim((string) ($response->json('variations.0.secure_url') ?? $response->json('secure_url') ?? ''));
            if ($mlId === '') {
                $this->recordUploadError($candidate, 'Mercado Libre no devolvió picture_id válido.', $actor);
                throw ValidationException::withMessages(['upload' => 'Mercado Libre no devolvió picture_id válido.']);
            }

            return AutopartesModel::transaction(function () use ($branch, $part, $account, $accountScope, $actor, $candidate, $inspected, $meta, $mlId, $secureUrl): AutomotiveMeliMediaCandidate {
                $sourceType = (string) ($meta['source_type'] ?? AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE);
                // P1-01: Nunca atribuir propiedad automática a imágenes pegadas desde portapapeles o archivos genéricos.
                $defaultAuth = $sourceType === AutomotiveMeliMediaCandidate::SOURCE_CAMERA_CAPTURE
                    ? AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
                    : AutomotiveMeliMediaCandidate::AUTH_PENDING;

                $wasAlreadyApproved = $candidate !== null
                    && $candidate->review_status === AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE
                    && $candidate->authorization_status === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED;

                $record = $candidate ?? new AutomotiveMeliMediaCandidate([
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_id' => (int) $account->getKey(),
                    'meli_account_scope' => $accountScope,
                    'source_type' => $sourceType,
                    'source_label' => (string) ($meta['source_label'] ?? 'Fotografía cargada'),
                    'authorization_status' => $defaultAuth,
                    'rights_evidence' => $defaultAuth === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
                        ? (string) ($meta['rights_evidence'] ?? 'Fotografía propia capturada por operador')
                        : null,
                    'created_by' => (int) $actor->getKey(),
                ]);

                $record->meli_account_id = (int) $account->getKey();
                $record->meli_account_scope = $accountScope;
                $record->picture_id = $mlId;
                $record->secure_url = $secureUrl !== '' ? $secureUrl : null;
                $record->sha256 = $inspected['sha256'];
                $record->width = $inspected['width'];
                $record->height = $inspected['height'];
                $record->size_bytes = $inspected['size_bytes'];
                $record->mime_type = $inspected['mime_type'];
                $record->shot_type = in_array($meta['shot_type'] ?? '', ['product', 'label', 'packaging'], true)
                    ? (string) $meta['shot_type']
                    : ($record->shot_type ?: AutomotiveMeliMediaCandidate::SHOT_PRODUCT);

                // P1-01: Subir una imagen a ML NO constituye automáticamente aprobación comercial.
                $record->approval_status = AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED;
                $record->review_status = $wasAlreadyApproved
                    ? AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE
                    : AutomotiveMeliMediaCandidate::STATUS_PENDING;
                $record->uploaded_at = now();
                $record->last_error = null;
                $record->appendAudit('uploaded_to_meli', (int) $actor->getKey(), [
                    'picture_id' => $mlId,
                    'auto_approved' => false,
                ]);
                $record->save();

                $this->syncDraftMediaCounters($branch, $part, $accountScope, (int) $account->getKey(), $actor);

                return $record->fresh();
            });
        } finally {
            if (is_string($tmpPath) && $tmpPath !== '' && file_exists($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * PASO 3.8: Aprobación comercial de un candidato (exige derechos autorizados).
     */
    public function approveCandidate(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
        User $actor,
        ?string $rightsEvidence = null,
    ): AutomotiveMeliMediaCandidate {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertCandidateBelongs($branch, $part, $candidate, $actor);

        if ($rightsEvidence !== null && trim($rightsEvidence) !== '') {
            $candidate->authorization_status = AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED;
            $candidate->rights_evidence = trim($rightsEvidence);
        }

        if ($candidate->authorization_status !== AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED) {
            throw ValidationException::withMessages([
                'authorization_status' => 'No se puede aprobar una fotografía sin derechos de uso autorizados.',
            ]);
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $candidate, $actor): AutomotiveMeliMediaCandidate {
            $candidate->review_status = AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE;
            $candidate->approval_status = filled($candidate->picture_id)
                ? AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED
                : AutomotiveMeliMediaCandidate::APPROVAL_APPROVED;
            $candidate->reviewed_by = (int) $actor->getKey();
            $candidate->reviewed_at = now();
            $candidate->appendAudit('approved', (int) $actor->getKey());
            $candidate->save();

            $this->syncDraftMediaCounters($branch, $part, (int) $candidate->meli_account_scope, $candidate->meli_account_id, $actor);

            return $candidate->fresh();
        });
    }

    public function rejectCandidate(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
        string $reason,
        User $actor,
    ): AutomotiveMeliMediaCandidate {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertCandidateBelongs($branch, $part, $candidate, $actor);

        return AutopartesModel::transaction(function () use ($branch, $part, $candidate, $reason, $actor): AutomotiveMeliMediaCandidate {
            $candidate->review_status = AutomotiveMeliMediaCandidate::STATUS_REJECTED;
            $candidate->approval_status = AutomotiveMeliMediaCandidate::APPROVAL_REJECTED;
            $candidate->is_primary = false;
            $candidate->last_error = trim($reason) !== '' ? trim($reason) : null;
            $candidate->reviewed_by = (int) $actor->getKey();
            $candidate->reviewed_at = now();
            $candidate->appendAudit('rejected', (int) $actor->getKey(), ['reason' => $reason]);
            $candidate->save();

            $this->syncDraftMediaCounters($branch, $part, (int) $candidate->meli_account_scope, $candidate->meli_account_id, $actor);

            return $candidate->fresh();
        });
    }

    public function setPrimary(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
        User $actor,
    ): AutomotiveMeliMediaCandidate {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertCandidateBelongs($branch, $part, $candidate, $actor);

        return AutopartesModel::transaction(function () use ($branch, $part, $candidate, $actor): AutomotiveMeliMediaCandidate {
            AutomotiveMeliMediaCandidate::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', (int) $candidate->meli_account_scope)
                ->update(['is_primary' => false]);

            $candidate->is_primary = true;
            $candidate->sort_order = 0;
            $candidate->appendAudit('set_primary', (int) $actor->getKey());
            $candidate->save();

            $this->syncDraftMediaCounters($branch, $part, (int) $candidate->meli_account_scope, $candidate->meli_account_id, $actor);

            return $candidate->fresh();
        });
    }

    /**
     * @param  list<int>  $orderedCandidateIds
     */
    public function reorder(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        ?int $meliAccountId,
        array $orderedCandidateIds,
        User $actor,
    ): void {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ($meliAccountId !== null && $meliAccountId > 0 && ! $this->accountAccess->hasAccess($actor, $meliAccountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        $accountScope = $meliAccountId ?? 0;

        AutopartesModel::transaction(function () use ($branch, $part, $accountScope, $orderedCandidateIds, $actor): void {
            foreach (array_values($orderedCandidateIds) as $index => $candidateId) {
                $item = AutomotiveMeliMediaCandidate::query()
                    ->whereKey((int) $candidateId)
                    ->where('automotive_part_id', $part->getKey())
                    ->where('branch_id', $branch->getKey())
                    ->where('meli_account_scope', $accountScope)
                    ->first();
                if ($item) {
                    $item->sort_order = $index;
                    $item->is_primary = ($index === 0);
                    $item->appendAudit('reordered', (int) $actor->getKey(), ['sort_order' => $index]);
                    $item->save();
                }
            }

            $this->syncDraftMediaCounters($branch, $part, $accountScope, $accountScope > 0 ? $accountScope : null, $actor);
        });
    }

    public function deleteCandidate(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
        User $actor,
    ): void {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        $this->assertCandidateBelongs($branch, $part, $candidate, $actor);

        AutopartesModel::transaction(function () use ($branch, $part, $candidate, $actor): void {
            $scope = (int) $candidate->meli_account_scope;
            $accountId = $candidate->meli_account_id;
            $candidate->delete();

            $this->syncDraftMediaCounters($branch, $part, $scope, $accountId, $actor);
        });
    }

    /**
     * Limpieza de temporales abandonados con prefijo ap_meli_img_ (> 15 min).
     */
    public static function cleanupAbandonedTempFiles(int $olderThanSeconds = 900): int
    {
        $pattern = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'ap_meli_img_*';
        $removed = 0;
        foreach (glob($pattern) ?: [] as $file) {
            if (is_file($file) && (time() - (int) @filemtime($file)) >= $olderThanSeconds) {
                if (@unlink($file)) {
                    $removed++;
                }
            }
        }

        return $removed;
    }

    /**
     * PASO 3.8: Actualiza media_count, media_status y primary_image_url estrictamente desde BD.
     */
    public function syncDraftMediaCounters(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        int $accountScope,
        ?int $meliAccountId,
        User $actor,
    ): void {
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
                'publish_status' => AutomotiveMeliDraft::PUBLISH_NOT_PUBLISHED,
                'draft_version' => 1,
            ]
        );

        // P1-02: Separar estrictamente contadores de candidatos, aprobadas y utilizables para publicación.
        // Una fotografía es utilizable SOLO si está aprobada, con derechos autorizados y picture_id real en ML.
        $allItems = AutomotiveMeliMediaCandidate::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountScope)
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $approvedItems = $allItems->filter(static fn (AutomotiveMeliMediaCandidate $c): bool => $c->review_status === AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE
            && $c->authorization_status === AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED
            && in_array($c->approval_status, [AutomotiveMeliMediaCandidate::APPROVAL_APPROVED, AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED], true));

        $usableItems = $approvedItems->filter(static fn (AutomotiveMeliMediaCandidate $c): bool => filled($c->picture_id)
            && $c->approval_status === AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED);

        $primary = $usableItems->first() ?? $approvedItems->first();
        $hasErrors = $allItems->contains('approval_status', AutomotiveMeliMediaCandidate::APPROVAL_ERROR);

        $draft->media_candidates_count = $allItems->count();
        $draft->media_approved_count = $approvedItems->count();
        $draft->media_usable_count = $usableItems->count();
        $draft->media_count = $usableItems->count();
        $draft->media_status = $usableItems->count() > 0
            ? AutomotiveMeliDraft::MEDIA_READY
            : ($hasErrors ? AutomotiveMeliDraft::MEDIA_ERROR : AutomotiveMeliDraft::MEDIA_PENDING);
        $draft->primary_image_url = $primary?->secure_url ?: null;
        $draft->draft_version = ((int) $draft->draft_version) + 1;
        $draft->updated_by = (int) $actor->getKey();

        $eval = $this->commercialValidator->evaluate($branch, $part, $draft, $meliAccountId, $actor);
        $draft->approval_status = $eval['approval_status'];
        $draft->save();
    }

    /**
     * @return list<array{label: string, url: string, mode: string}>
     */
    public function buildAssistedSearchLinks(string $brand, string $mpn, string $description): array
    {
        $query = trim(implode(' ', array_filter([$brand, $mpn !== '' ? $mpn : $description])));
        if ($query === '') {
            return [];
        }
        $encoded = urlencode($query);

        return [
            [
                'label' => 'Buscar en Google Imágenes (asistido)',
                'url' => "https://www.google.com/search?tbm=isch&q={$encoded}",
                'mode' => 'manual_assisted',
            ],
            [
                'label' => 'Buscar catálogo web del fabricante (asistido)',
                'url' => "https://www.google.com/search?q={$encoded}+official+catalog+part+number",
                'mode' => 'manual_assisted',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryMeliCatalogProducts(MeliAccount $account, string $query): array
    {
        try {
            $response = $this->apiClient->request(
                $account,
                'get',
                '/products/search',
                ['site_id' => 'MLM', 'status' => 'active', 'q' => mb_substr($query, 0, 100), 'limit' => 5],
                true,
                [],
                2
            );
        } catch (\Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $results = $response->json('results');
        if (! is_array($results)) {
            return [];
        }

        $out = [];
        foreach ($results as $item) {
            if (! is_array($item) || empty($item['id'])) {
                continue;
            }
            $out[] = [
                'id' => (string) $item['id'],
                'name' => (string) ($item['name'] ?? ''),
                'attributes' => is_array($item['attributes'] ?? null) ? $item['attributes'] : [],
                'picture_url' => is_array($item['pictures'] ?? null) && ! empty($item['pictures'][0]['url'])
                    ? (string) $item['pictures'][0]['url']
                    : null,
            ];
        }

        return $out;
    }

    /**
     * P1-03: Exige coincidencia de MARCA + MPN o GTIN verificado (nunca solo MPN/OEM ni título).
     *
     * @param  array<string, mixed>  $catalogItem
     */
    private function isExactCatalogMatch(array $catalogItem, string $verifiedBrand, string $mpn, string $verifiedGtin): bool
    {
        $normMpn = AutomotivePart::normalizeCode($mpn);
        $normBrand = mb_strtoupper(trim($verifiedBrand));
        $attrs = is_array($catalogItem['attributes'] ?? null) ? $catalogItem['attributes'] : [];

        $mpnMatches = false;
        $brandMatches = false;

        foreach ($attrs as $attr) {
            if (! is_array($attr)) {
                continue;
            }
            $id = strtoupper((string) ($attr['id'] ?? ''));
            $val = trim((string) ($attr['value_name'] ?? ($attr['value'] ?? '')));
            if ($val === '') {
                continue;
            }
            if ($verifiedGtin !== '' && in_array($id, ['GTIN', 'UPC', 'EAN'], true) && $val === $verifiedGtin) {
                return true;
            }
            if ($normMpn !== null && in_array($id, ['PART_NUMBER', 'MPN', 'OEM'], true) && AutomotivePart::normalizeCode($val) === $normMpn) {
                $mpnMatches = true;
            }
            if ($normBrand !== '' && $id === 'BRAND' && mb_strtoupper($val) === $normBrand) {
                $brandMatches = true;
            }
        }

        return $mpnMatches && $brandMatches;
    }

    private function recordUploadError(?AutomotiveMeliMediaCandidate $candidate, string $message, User $actor): void
    {
        if (! $candidate) {
            return;
        }
        $candidate->approval_status = AutomotiveMeliMediaCandidate::APPROVAL_ERROR;
        $candidate->last_error = $message;
        $candidate->appendAudit('upload_failed', (int) $actor->getKey(), ['error' => $message]);
        $candidate->save();
    }

    private function assertCandidateBelongs(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        AutomotiveMeliMediaCandidate $candidate,
        User $actor,
    ): void {
        if ((int) $candidate->branch_id !== (int) $branch->getKey() || (int) $candidate->automotive_part_id !== (int) $part->getKey()) {
            abort(404, 'Candidato de fotografía no encontrado en esta sucursal/autoparte.');
        }

        $accountId = (int) ($candidate->meli_account_id ?? $candidate->meli_account_scope);
        if ($accountId > 0 && ! $this->accountAccess->hasAccess($actor, $accountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre asociada a esta fotografía.');
        }
    }
}
