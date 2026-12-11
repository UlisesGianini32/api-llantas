<?php

namespace App\Services\Autopartes\Meli;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliDraft;
use App\Models\AutomotiveMeliMediaCandidate;
use App\Models\AutomotiveMeliPublication;
use App\Models\AutomotivePart;
use App\Models\AutopartesModel;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MercadoLibre\MeliAccountAccessService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use App\Support\AutopartesConnectionGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PASO 4.1–4.5 + P0-04 + P1-02, P1-03, P1-05 & P1-06:
 * Publicador exclusivo de Autopartes Hermosillo en Mercado Libre.
 *
 * - P0-04: Persiste MLM ID inmediatamente tras POST /items (antes de descripción) y conserva cupo
 *   dentro de la ventana de reconciliación ante búsquedas vacías.
 * - P1-02: Elimina presunción automática de condition=new; exige condición explícita y verificada.
 * - P1-03: Reutiliza registros en estado 'error' preservando auditoría; protege validated/publishing/paused/unknown contra duplicados.
 * - P1-05: Elimina estimaciones fijas (13.5%, 17.5%, $110); reporta costos como pendientes de consulta oficial ML.
 * - P1-06: Valida payload completo (sin SELLER_SKU duplicado, peso/dimensiones, tienda oficial, aprobación ligada a versión exacta).
 */
class AutomotiveMeliPublishService
{
    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliAccountAccessService $accountAccess,
        private readonly AutomotiveMeliCommercialValidator $commercialValidator,
        private readonly AutomotiveMeliReservationService $reservationService,
    ) {}

    public function approveChannelPrice(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        int $meliAccountId,
        float $channelPriceMxn,
        User $actor,
    ): AutomotiveMeliDraft {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! $this->accountAccess->hasAccess($actor, $meliAccountId)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }
        if ($channelPriceMxn <= 0) {
            throw ValidationException::withMessages(['channel_price_mxn' => 'El precio de canal Mercado Libre debe ser mayor a $0.00 MXN.']);
        }

        return AutopartesModel::transaction(function () use ($branch, $part, $meliAccountId, $channelPriceMxn, $actor): AutomotiveMeliDraft {
            $draft = AutomotiveMeliDraft::query()->firstOrCreate(
                [
                    'automotive_part_id' => $part->getKey(),
                    'branch_id' => $branch->getKey(),
                    'meli_account_scope' => $meliAccountId,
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

            $draft->channel_price_mxn = number_format(round($channelPriceMxn, 2), 2, '.', '');
            $draft->channel_price_approved_by = (int) $actor->getKey();
            $draft->channel_price_approved_at = now();
            $draft->draft_version = ((int) $draft->draft_version) + 1;
            $draft->updated_by = (int) $actor->getKey();
            $draft->save();

            return $draft->fresh();
        });
    }

    /**
     * PASO 4.3 + P1-02 + P1-05 + P1-06: Vista previa local (cero escrituras).
     *
     * @return array<string, mixed>
     */
    public function buildPreview(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        MeliAccount $account,
        int $quantityToAllocate,
        User $actor,
    ): array {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a la cuenta de Mercado Libre seleccionada.');
        }

        $accountId = (int) $account->getKey();
        $draft = AutomotiveMeliDraft::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountId)
            ->first();

        $stock = $this->reservationService->stockBreakdown($branch, $part);
        $eval = $this->commercialValidator->evaluate($branch, $part, $draft, $accountId, $actor);

        $blockingReasons = $eval['blocking_reasons'];
        $warnings = [];

        // P1-02: Condición física explícita y verificada (nunca presumir condition='new' automáticamente)
        $condition = trim((string) ($draft?->condition ?? ''));
        $conditionVerified = (bool) ($draft?->condition_verified ?? false);
        if ($condition === '' || ! $conditionVerified) {
            $blockingReasons[] = 'La condición física del producto debe confirmarse y verificarse explícitamente antes de publicar (no se presume new automáticamente).';
        }

        // Precio específico de canal ML aprobado
        $channelPrice = ($draft && $draft->channel_price_mxn !== null && (float) $draft->channel_price_mxn > 0 && $draft->channel_price_approved_by !== null)
            ? round((float) $draft->channel_price_mxn, 2)
            : null;

        if ($channelPrice === null) {
            $blockingReasons[] = 'Falta precio específico de canal Mercado Libre MXN aprobado explícitamente.';
        }

        if ($quantityToAllocate <= 0) {
            $blockingReasons[] = 'La cantidad de cupo destinada a Mercado Libre debe ser al menos 1.';
        } elseif ($stock['available_for_pos_and_other_channels'] < $quantityToAllocate) {
            $blockingReasons[] = "Stock físico disponible insuficiente en {$branch->code} (solicitado: {$quantityToAllocate}, disponible: {$stock['available_for_pos_and_other_channels']}).";
        }

        // Fotografías utilizables reales en ML (aprobadas + autorizadas + picture_id)
        $usablePictures = AutomotiveMeliMediaCandidate::query()
            ->where('automotive_part_id', $part->getKey())
            ->where('branch_id', $branch->getKey())
            ->where('meli_account_scope', $accountId)
            ->where('approval_status', AutomotiveMeliMediaCandidate::APPROVAL_UPLOADED)
            ->where('review_status', AutomotiveMeliMediaCandidate::STATUS_APPROVED_REFERENCE)
            ->where('authorization_status', AutomotiveMeliMediaCandidate::AUTH_AUTHORIZED)
            ->whereNotNull('picture_id')
            ->orderByDesc('is_primary')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($usablePictures->isEmpty()) {
            $blockingReasons[] = 'No existen fotografías aprobadas y cargadas con picture_id utilizable para esta cuenta ML.';
        }

        $listingType = (string) ($draft?->listing_type_id ?: 'gold_special');
        $stableSku = $this->buildStableSku($branch, $part);

        // P1-06: Construir atributos evitando duplicados (incluyendo SELLER_SKU)
        $attributes = is_array($draft?->attributes_json) ? array_values($draft->attributes_json) : [];
        if (filled($draft?->verified_brand) && ! $this->hasAttributeId($attributes, 'BRAND')) {
            $attributes[] = ['id' => 'BRAND', 'value_name' => (string) $draft->verified_brand];
        }
        if (filled($draft?->commercial_mpn ?: $part->manufacturer_part_number) && ! $this->hasAttributeId($attributes, 'PART_NUMBER')) {
            $attributes[] = ['id' => 'PART_NUMBER', 'value_name' => (string) ($draft?->commercial_mpn ?: $part->manufacturer_part_number)];
        }
        if (filled($draft?->model_name) && ! $this->hasAttributeId($attributes, 'MODEL')) {
            $attributes[] = ['id' => 'MODEL', 'value_name' => (string) $draft->model_name];
        }
        if ($draft?->gtin_verified && filled($draft->universal_code) && ! $this->hasAttributeId($attributes, 'GTIN')) {
            $attributes[] = ['id' => 'GTIN', 'value_name' => (string) $draft->universal_code];
        }
        if (! $this->hasAttributeId($attributes, 'SELLER_SKU')) {
            $attributes[] = ['id' => 'SELLER_SKU', 'value_name' => $stableSku];
        }

        // Incluir peso y dimensiones de paquete en payload si fueron capturados (P1-06)
        $packageAttrs = [
            'PACKAGE_WEIGHT' => $draft?->package_weight_grams ? $draft->package_weight_grams.' g' : null,
            'PACKAGE_LENGTH' => $draft?->package_length_cm ? $draft->package_length_cm.' cm' : null,
            'PACKAGE_WIDTH' => $draft?->package_width_cm ? $draft->package_width_cm.' cm' : null,
            'PACKAGE_HEIGHT' => $draft?->package_height_cm ? $draft->package_height_cm.' cm' : null,
        ];
        foreach ($packageAttrs as $attrId => $attrVal) {
            if ($attrVal !== null && ! $this->hasAttributeId($attributes, $attrId)) {
                $attributes[] = ['id' => $attrId, 'value_name' => $attrVal];
            }
        }

        $pictureIds = $usablePictures->map(static fn (AutomotiveMeliMediaCandidate $p): string => (string) $p->picture_id)->values()->all();
        $picturesHash = hash('sha256', (string) json_encode($pictureIds));

        $payload = [
            'title' => (string) ($draft?->commercial_title ?? ''),
            'category_id' => (string) ($draft?->meli_category_id ?? ''),
            'price' => $channelPrice,
            'currency_id' => 'MXN',
            'available_quantity' => max(0, $quantityToAllocate),
            'buying_mode' => 'buy_it_now',
            'condition' => $condition,
            'listing_type_id' => $listingType,
            'seller_custom_field' => $stableSku,
            'pictures' => array_map(static fn (string $id): array => ['id' => $id], $pictureIds),
            'attributes' => $attributes,
        ];

        // Tienda oficial solo si está autorizada en la cuenta ML
        if ($account->official_store_id !== null) {
            $payload['official_store_id'] = (int) $account->official_store_id;
        }
        if (filled($draft?->warranty_text)) {
            $payload['sale_terms'] = [
                ['id' => 'WARRANTY_TYPE', 'value_name' => 'Garantía del vendedor'],
                ['id' => 'WARRANTY_TIME', 'value_name' => (string) $draft->warranty_text],
            ];
        }

        if ($draft && is_array($draft->compatibilities_json) && count($draft->compatibilities_json) === 0) {
            $warnings[] = 'Sin compatibilidades vehiculares registradas; confirme si la categoría las requiere.';
        }

        $blockingReasons = array_values(array_unique($blockingReasons));

        return [
            'validation_mode' => 'local_preview_only',
            'eligible' => $blockingReasons === [],
            'blocking_reasons' => $blockingReasons,
            'warnings' => $warnings,
            'approval_binding' => [
                'draft_version' => (int) ($draft?->draft_version ?? 1),
                'meli_account_id' => $accountId,
                'channel_price_mxn' => $channelPrice !== null ? number_format($channelPrice, 2, '.', '') : null,
                'pictures_hash' => $picturesHash,
                'quantity_to_allocate' => $quantityToAllocate,
            ],
            'account' => [
                'id' => $accountId,
                'nickname' => (string) $account->nickname,
                'meli_user_id' => (string) $account->meli_user_id,
                'official_store_id' => $account->official_store_id,
            ],
            'stable_sku' => $stableSku,
            'channel_price_mxn' => $channelPrice !== null ? number_format($channelPrice, 2, '.', '') : null,
            // P1-05: Sin estimaciones fijas (13.5%, 17.5%, $110). Mostrar estado pendiente de consulta oficial.
            'costs' => [
                'status' => 'pending_official_lookup',
                'commission_mxn' => null,
                'shipping_mxn' => null,
                'note' => 'Costo pendiente de consultar mediante endpoints oficiales de Mercado Libre según categoría, precio, tipo de publicación, peso y dimensiones. No usar estimaciones no verificadas para aprobar rentabilidad.',
            ],
            'stock' => $stock,
            'quantity_to_allocate' => $quantityToAllocate,
            'usable_pictures' => $usablePictures->map(static fn (AutomotiveMeliMediaCandidate $p): array => [
                'id' => (int) $p->id,
                'picture_id' => (string) $p->picture_id,
                'secure_url' => $p->secure_url,
                'is_primary' => (bool) $p->is_primary,
            ])->values()->all(),
            'payload' => $payload,
            'description' => (string) ($draft?->commercial_description ?? ''),
        ];
    }

    /**
     * P0-04 & P1-03: Publicación individual con reutilización segura de registros en 'error',
     * protección transaccional contra duplicados y persistencia inmediata del MLM ID antes de descripción.
     */
    public function publishSingle(
        AutomotiveBranch $branch,
        AutomotivePart $part,
        MeliAccount $account,
        int $quantityToAllocate,
        User $actor,
        ?string $idempotencyKey = null,
    ): AutomotiveMeliPublication {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ((bool) config('autopartes.block_external_channels', false)
            || ! (bool) config('autopartes.meli.meli_writes_enabled', false)
            || ! (bool) config('autopartes.meli.publish_enabled', false)) {
            abort(403, 'La publicación real en Mercado Libre está deshabilitada por banderas de seguridad.');
        }

        $preview = $this->buildPreview($branch, $part, $account, $quantityToAllocate, $actor);
        if (! $preview['eligible']) {
            throw ValidationException::withMessages([
                'publish' => 'La autoparte no cumple las validaciones de publicación: '.implode(' ', $preview['blocking_reasons']),
            ]);
        }

        $accountId = (int) $account->getKey();
        $stableSku = (string) $preview['stable_sku'];
        $idemKey = trim((string) ($idempotencyKey ?: "pub:{$branch->code}:{$accountId}:{$part->getKey()}:".Str::uuid()));
        $binding = $preview['approval_binding'];

        // P1-03: Bloqueo transaccional y reutilización segura de registro en estado 'error'
        $publication = AutopartesModel::transaction(function () use ($branch, $part, $account, $accountId, $stableSku, $preview, $quantityToAllocate, $idemKey, $binding, $actor): AutomotiveMeliPublication {
            $byIdem = AutomotiveMeliPublication::query()
                ->where('idempotency_key', $idemKey)
                ->lockForUpdate()
                ->first();

            if ($byIdem) {
                throw ValidationException::withMessages([
                    'publish' => "Clave de idempotencia ya utilizada en publicación id={$byIdem->id} (estado={$byIdem->local_status}).",
                ]);
            }

            $existing = AutomotiveMeliPublication::query()
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_id', $accountId)
                ->where('stable_sku', $stableSku)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                // Proteger TODOS los estados activos/ambiguos/pausados contra duplicados
                if ($existing->local_status !== AutomotiveMeliPublication::STATUS_ERROR) {
                    throw ValidationException::withMessages([
                        'publish' => "Publicación duplicada bloqueada: ya existe un registro en estado [{$existing->local_status}] para {$stableSku} (id={$existing->id}).",
                    ]);
                }

                // Reutilizar registro fallido ('error') preservando historial en audit_log_json
                $existing->published_price_mxn = $preview['channel_price_mxn'];
                $existing->published_quantity = $quantityToAllocate;
                $existing->listing_type_id = (string) $preview['payload']['listing_type_id'];
                $existing->local_status = AutomotiveMeliPublication::STATUS_VALIDATED;
                $existing->idempotency_key = $idemKey;
                $existing->last_error = null;
                $existing->partial_failures_json = [];
                $existing->payload_snapshot_json = $preview['payload'];
                $existing->approved_draft_version = (int) $binding['draft_version'];
                $existing->approved_pictures_hash = (string) $binding['pictures_hash'];
                $existing->updated_by = (int) $actor->getKey();
                $existing->appendAudit('retry_revalidated_from_error', (int) $actor->getKey(), ['quantity' => $quantityToAllocate]);
                $existing->save();

                return $existing;
            }

            $pub = AutomotiveMeliPublication::create([
                'automotive_part_id' => $part->getKey(),
                'branch_id' => $branch->getKey(),
                'meli_account_id' => $accountId,
                'seller_id' => (string) $account->meli_user_id,
                'official_store_id' => $account->official_store_id,
                'stable_sku' => $stableSku,
                'published_price_mxn' => $preview['channel_price_mxn'],
                'published_quantity' => $quantityToAllocate,
                'allocated_quota' => 0,
                'listing_type_id' => (string) $preview['payload']['listing_type_id'],
                'local_status' => AutomotiveMeliPublication::STATUS_VALIDATED,
                'idempotency_key' => $idemKey,
                'approved_draft_version' => (int) $binding['draft_version'],
                'approved_pictures_hash' => (string) $binding['pictures_hash'],
                'payload_snapshot_json' => $preview['payload'],
                'created_by' => (int) $actor->getKey(),
                'updated_by' => (int) $actor->getKey(),
            ]);
            $pub->appendAudit('validated', (int) $actor->getKey(), ['quantity' => $quantityToAllocate]);
            $pub->save();

            return $pub;
        });

        try {
            $this->reservationService->allocateChannelQuota($branch, $part, $accountId, $quantityToAllocate, $actor, $publication);
        } catch (Throwable $e) {
            $publication->update([
                'local_status' => AutomotiveMeliPublication::STATUS_ERROR,
                'last_error' => $e->getMessage(),
            ]);

            throw $e;
        }

        $windowMinutes = max(5, (int) config('autopartes.meli.reconciliation_window_minutes', 30));
        $publication->local_status = AutomotiveMeliPublication::STATUS_PUBLISHING;
        $publication->reconciliation_window_until = now()->addMinutes($windowMinutes);
        $publication->appendAudit('publishing_started', (int) $actor->getKey());
        $publication->save();

        // Enviar POST /items con 1 solo intento (NUNCA reintentar automáticamente si hay timeout)
        try {
            $this->apiClient->ensureFreshAccessToken($account, false);
            $response = $this->apiClient->request(
                $account,
                'post',
                '/items',
                $preview['payload'],
                true,
                [],
                1
            );
        } catch (ConnectionException $e) {
            $publication->local_status = AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT;
            $publication->last_error = 'Timeout/error de conexión en POST /items: '.$e->getMessage();
            $publication->appendAudit('unknown_result_timeout', (int) $actor->getKey(), ['error' => $e->getMessage()]);
            $publication->save();

            return $publication->fresh();
        } catch (MeliApiRequestException $e) {
            $status = $e->httpStatus();
            if ($status === 0) {
                $publication->local_status = AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT;
                $publication->last_error = 'Timeout/error de conexión en POST /items: '.$e->getMessage();
                $publication->appendAudit('unknown_result_timeout', (int) $actor->getKey(), ['error' => $e->getMessage()]);
                $publication->save();

                return $publication->fresh();
            }
            if ($status === 429 || $status >= 500) {
                $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
                $publication->last_error = "HTTP {$status} en POST /items: ".$e->getMessage();
                $publication->appendAudit('reconciliation_required', (int) $actor->getKey(), ['http_status' => $status]);
                $publication->save();

                return $publication->fresh();
            }

            // Error determinista 4xx -> liberar cupo (confirmado no creado) y marcar error
            $this->reservationService->allocateChannelQuota($branch, $part, $accountId, 0, $actor, $publication, true);
            $publication->local_status = AutomotiveMeliPublication::STATUS_ERROR;
            $publication->last_error = $e->getMessage();
            $publication->appendAudit('publish_error_4xx', (int) $actor->getKey(), ['http_status' => $status, 'error' => $e->getMessage()]);
            $publication->save();

            return $publication->fresh();
        }

        $mlmId = trim((string) ($response->json('id') ?? ''));
        if ($mlmId === '') {
            $publication->local_status = AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT;
            $publication->last_error = 'Mercado Libre devolvió 200 sin id de publicación.';
            $publication->appendAudit('unknown_result_missing_id', (int) $actor->getKey());
            $publication->save();

            return $publication->fresh();
        }

        // P0-04: Persistir MLM ID INMEDIATAMENTE antes de intentar descripción u operaciones posteriores
        AutopartesModel::transaction(function () use ($publication, $branch, $part, $accountId, $mlmId, $response, $actor): void {
            $publication->mlm_id = $mlmId;
            $publication->catalog_product_id = $response->json('catalog_product_id') ?: null;
            $publication->user_product_id = $response->json('user_product_id') ?: null;
            $publication->remote_status = (string) ($response->json('status') ?: 'active');
            $publication->local_status = AutomotiveMeliPublication::STATUS_PUBLISHED;
            $publication->last_synced_at = now();
            $publication->appendAudit('mlm_id_persisted', (int) $actor->getKey(), ['mlm_id' => $mlmId]);
            $publication->save();

            AutomotiveMeliDraft::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', $accountId)
                ->update([
                    'publish_status' => AutomotiveMeliDraft::PUBLISH_PUBLISHED,
                    'mlm_id' => $mlmId,
                    'ml_permalink' => $response->json('permalink') ?: null,
                ]);
        });

        // Paso posterior: descripción (si falla, MLM ID ya está seguro en BD y pasa a partially_published)
        $partialFailures = [];
        $description = trim((string) ($preview['description'] ?? ''));
        if ($description !== '') {
            try {
                $this->apiClient->request(
                    $account,
                    'post',
                    '/items/'.urlencode($mlmId).'/description',
                    ['plain_text' => $description],
                    true,
                    [],
                    1
                );
            } catch (Throwable $descErr) {
                $partialFailures[] = ['step' => 'description', 'error' => $descErr->getMessage()];
            }
        }

        if ($partialFailures !== []) {
            $publication->local_status = AutomotiveMeliPublication::STATUS_PARTIALLY_PUBLISHED;
            $publication->partial_failures_json = $partialFailures;
            $publication->last_error = $partialFailures[0]['error'];
            $publication->appendAudit('partially_published', (int) $actor->getKey(), ['failures' => $partialFailures]);
            $publication->save();

            AutomotiveMeliDraft::query()
                ->where('automotive_part_id', $part->getKey())
                ->where('branch_id', $branch->getKey())
                ->where('meli_account_scope', $accountId)
                ->update(['last_error' => $partialFailures[0]['error']]);
        }

        return $publication->fresh();
    }

    /**
     * P0-04: Reconciliación segura de publicaciones ambiguas.
     * - Si la búsqueda por seller_sku devuelve 0 resultados, CONSERVA el cupo mientras la ventana
     *   de reconciliación esté abierta (o si no hay confirmación explícita de liberación).
     * - Actualiza consistentemente publicación y borrador al recuperar el MLM ID.
     */
    public function reconcilePublication(
        AutomotiveBranch $branch,
        AutomotiveMeliPublication $publication,
        MeliAccount $account,
        User $actor,
        bool $confirmReleaseAfterWindow = false,
    ): AutomotiveMeliPublication {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if ((bool) config('autopartes.block_external_channels', false)) {
            abort(403, 'La reconciliación externa contra Mercado Libre está bloqueada por AUTOPARTES_BLOCK_EXTERNAL_CHANNELS.');
        }
        if ((int) $publication->branch_id !== (int) $branch->getKey() || (int) $publication->meli_account_id !== (int) $account->getKey()) {
            abort(403, 'La publicación no pertenece a la sucursal o cuenta indicada.');
        }
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a esta cuenta de Mercado Libre.');
        }

        $searchRes = $this->apiClient->request(
            $account,
            'get',
            '/users/'.urlencode((string) $account->meli_user_id).'/items/search',
            ['seller_sku' => $publication->stable_sku],
            true,
            [],
            2
        );

        $results = $searchRes->json('results');
        $foundIds = is_array($results) ? array_values(array_filter(array_map('strval', $results))) : [];
        $publication->reconciliation_attempts = ((int) $publication->reconciliation_attempts) + 1;

        if (count($foundIds) === 1) {
            $mlmId = $foundIds[0];
            $itemRes = $this->apiClient->request($account, 'get', '/items/'.urlencode($mlmId), [], true, [], 2);
            $remoteStatus = (string) ($itemRes->json('status') ?: 'active');

            AutopartesModel::transaction(function () use ($publication, $branch, $account, $mlmId, $remoteStatus, $itemRes, $actor): void {
                $publication->mlm_id = $mlmId;
                $publication->remote_status = $remoteStatus;
                $publication->local_status = $remoteStatus === 'paused'
                    ? AutomotiveMeliPublication::STATUS_PAUSED
                    : AutomotiveMeliPublication::STATUS_PUBLISHED;
                $publication->last_synced_at = now();
                $publication->reconciled_at = now();
                $publication->last_error = null;
                $publication->appendAudit('reconciled_recovered', (int) $actor->getKey(), ['mlm_id' => $mlmId, 'remote_status' => $remoteStatus]);
                $publication->save();

                AutomotiveMeliDraft::query()
                    ->where('automotive_part_id', $publication->automotive_part_id)
                    ->where('branch_id', $branch->getKey())
                    ->where('meli_account_scope', (int) $account->getKey())
                    ->update([
                        'publish_status' => AutomotiveMeliDraft::PUBLISH_PUBLISHED,
                        'mlm_id' => $mlmId,
                        'ml_permalink' => $itemRes->json('permalink') ?: null,
                        'last_error' => null,
                    ]);
            });

            return $publication->fresh();
        }

        if (count($foundIds) > 1) {
            $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
            $publication->last_error = 'Reconciliación ambigua: Mercado Libre devolvió '.count($foundIds).' publicaciones para SKU '.$publication->stable_sku;
            $publication->appendAudit('reconcile_ambiguous', (int) $actor->getKey(), ['found_ids' => $foundIds]);
            $publication->save();

            return $publication->fresh();
        }

        // P0-04: 0 resultados -> NO liberar cupo automáticamente mientras la ventana esté vigente o sin confirmación explícita
        $windowStillOpen = $publication->reconciliation_window_until !== null && $publication->reconciliation_window_until->isFuture();
        if ($windowStillOpen || ! $confirmReleaseAfterWindow) {
            $publication->local_status = AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED;
            $publication->last_synced_at = now();
            $publication->last_error = $windowStillOpen
                ? 'Búsqueda temporalmente vacía dentro de la ventana de reconciliación; cupo conservado hasta confirmar.'
                : 'Búsqueda vacía tras ventana de reconciliación; requiere confirmación humana explícita para liberar el cupo.';
            $publication->appendAudit('reconcile_empty_quota_retained', (int) $actor->getKey(), [
                'attempt' => $publication->reconciliation_attempts,
                'window_still_open' => $windowStillOpen,
            ]);
            $publication->save();

            return $publication->fresh();
        }

        // Ventana vencida + confirmación humana explícita -> liberar cupo y marcar error conciliado
        $part = AutomotivePart::query()->findOrFail($publication->automotive_part_id);
        $this->reservationService->allocateChannelQuota($branch, $part, (int) $account->getKey(), 0, $actor, $publication, true);
        $publication->local_status = AutomotiveMeliPublication::STATUS_ERROR;
        $publication->last_error = 'Reconciliado tras ventana con confirmación humana: no existe publicación remota. Cupo liberado.';
        $publication->last_synced_at = now();
        $publication->reconciled_at = now();
        $publication->appendAudit('reconciled_confirmed_not_found', (int) $actor->getKey());
        $publication->save();

        return $publication->fresh();
    }

    public function pausePublication(
        AutomotiveBranch $branch,
        AutomotiveMeliPublication $publication,
        MeliAccount $account,
        User $actor,
    ): AutomotiveMeliPublication {
        AutopartesConnectionGuard::assertDedicatedConnectionSafe();
        if (! (bool) config('autopartes.meli.meli_writes_enabled', false)) {
            abort(403, 'Las escrituras hacia Mercado Libre están deshabilitadas.');
        }
        if ((int) $publication->branch_id !== (int) $branch->getKey() || (int) $publication->meli_account_id !== (int) $account->getKey()) {
            abort(403, 'La publicación no pertenece a la sucursal o cuenta indicada.');
        }
        if (! $this->accountAccess->hasAccess($actor, $account)) {
            abort(403, 'No tiene acceso autorizado a esta cuenta de Mercado Libre.');
        }
        if (blank($publication->mlm_id)) {
            throw ValidationException::withMessages(['publication' => 'La publicación no tiene MLM ID asignado.']);
        }

        $this->apiClient->request(
            $account,
            'put',
            '/items/'.urlencode((string) $publication->mlm_id),
            ['status' => 'paused'],
            true,
            [],
            2
        );

        $publication->local_status = AutomotiveMeliPublication::STATUS_PAUSED;
        $publication->remote_status = 'paused';
        $publication->last_synced_at = now();
        $publication->updated_by = (int) $actor->getKey();
        $publication->appendAudit('paused', (int) $actor->getKey());
        $publication->save();

        return $publication->fresh();
    }

    /**
     * @param  list<array{part_id: int, quantity: int, idempotency_key?: string}>  $items
     * @return array{results: list<array<string, mixed>>}
     */
    public function publishBatch(
        AutomotiveBranch $branch,
        MeliAccount $account,
        array $items,
        bool $confirmed,
        User $actor,
    ): array {
        if (! (bool) config('autopartes.meli.meli_writes_enabled', false) || ! (bool) config('autopartes.meli.bulk_publish_enabled', false)) {
            abort(403, 'La publicación masiva está deshabilitada por banderas de seguridad.');
        }
        if (! $confirmed) {
            throw ValidationException::withMessages(['confirmed' => 'La publicación masiva requiere confirmación explícita de productos, cuenta y cantidades.']);
        }
        if (count($items) === 0 || count($items) > 5) {
            throw ValidationException::withMessages(['items' => 'El lote masivo permite entre 1 y 5 autopartes.']);
        }

        $results = [];
        foreach ($items as $entry) {
            $partId = (int) ($entry['part_id'] ?? 0);
            $qty = (int) ($entry['quantity'] ?? 0);
            $part = AutomotivePart::query()->find($partId);
            if (! $part) {
                $results[] = ['part_id' => $partId, 'ok' => false, 'error' => 'Autoparte no encontrada.'];

                continue;
            }
            try {
                $pub = $this->publishSingle($branch, $part, $account, $qty, $actor, $entry['idempotency_key'] ?? null);
                $results[] = [
                    'part_id' => $partId,
                    'code' => $part->code,
                    'ok' => in_array($pub->local_status, [AutomotiveMeliPublication::STATUS_PUBLISHED, AutomotiveMeliPublication::STATUS_PARTIALLY_PUBLISHED], true),
                    'local_status' => $pub->local_status,
                    'mlm_id' => $pub->mlm_id,
                    'error' => $pub->last_error,
                ];
            } catch (Throwable $e) {
                $results[] = ['part_id' => $partId, 'code' => $part->code, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        return ['results' => $results];
    }

    public function buildStableSku(AutomotiveBranch $branch, AutomotivePart $part): string
    {
        return strtoupper($branch->code).'-'.preg_replace('/[^A-Z0-9\-_]/', '', strtoupper((string) $part->code));
    }

    /** @param list<array<string, mixed>> $attributes */
    private function hasAttributeId(array $attributes, string $id): bool
    {
        foreach ($attributes as $attr) {
            if (is_array($attr) && strtoupper((string) ($attr['id'] ?? '')) === $id) {
                return true;
            }
        }

        return false;
    }
}
