<?php

declare(strict_types=1);

namespace App\Services\Llantas\Meli;

use App\Models\Llanta;
use App\Models\MeliAccount;
use App\Models\MeliPublication;
use App\Models\ProductoCompuesto;
use App\Services\InventoryMeliStockOwnershipService;
use Illuminate\Support\Collection;

class TireMeliCatalogService
{
    public const KIND_LLANTA = 'llanta';

    public const KIND_COMPUESTO = 'compuesto';

    public const MATCH_EXACT = 'exact';

    public const MATCH_AMBIGUOUS = 'ambiguous';

    public const MATCH_UNKNOWN = 'unknown';

    public const SKU_OK = 'ok';

    public const SKU_MISSING = 'missing_sku';

    public const SKU_CONFLICT = 'sku_conflict';

    public const SKU_VARIATION_CONFLICT = 'variation_sku_conflict';

    public const CONFIRMATION_PENDING = 'pending';

    public const CONFIRMATION_CONFIRMED = 'confirmed';

    public const CONFIRMATION_UNVERIFIED = 'unverified';

    public const CONFIRMATION_FAILED = 'failed';

    public function __construct(
        private readonly InventoryMeliStockOwnershipService $stockOwnership,
    ) {}

    /**
     * Resuelve las cuentas de Mercado Libre con credenciales disponibles.
     *
     * @return Collection<int, MeliAccount>
     */
    public function resolveAccounts(?string $accountFilter = null): Collection
    {
        $query = MeliAccount::query()
            ->with('user')
            ->where(function ($q): void {
                $q->where(function ($sub): void {
                    $sub->whereNotNull('access_token')
                        ->where('access_token', '!=', '');
                })->orWhere(function ($sub): void {
                    $sub->whereNotNull('refresh_token')
                        ->where('refresh_token', '!=', '');
                });
            })
            ->whereNotNull('meli_user_id')
            ->where('meli_user_id', '!=', '')
            ->orderByDesc('is_default')
            ->orderBy('id');

        $filter = trim((string) $accountFilter);
        if ($filter !== '') {
            $query->where(function ($q) use ($filter): void {
                if (ctype_digit($filter)) {
                    $q->where('id', (int) $filter)
                        ->orWhere('meli_user_id', $filter);
                } else {
                    $q->where('meli_user_id', $filter)
                        ->orWhere('nickname', $filter);
                }
            });
        }

        return $query->get();
    }

    public function normalizeSku(?string $sku): string
    {
        return trim((string) $sku);
    }

    public function canonicalSku(?string $sku): string
    {
        return mb_strtoupper($this->normalizeSku($sku));
    }

    /**
     * Resuelve un SKU contra el catálogo local exclusivo de llantas y compuestos.
     * Jamás confunde pares (-2) o juegos de cuatro (-4) con llantas individuales,
     * ni cruza con SYSCOM, Beauty o Autopartes.
     *
     * @return array{
     *     status: string,
     *     kind: ?string,
     *     tipo: ?string,
     *     sku: string,
     *     model: Llanta|ProductoCompuesto|null,
     *     reason: ?string
     * }
     */
    public function resolveTireEntityBySku(string $sku): array
    {
        $cleanSku = $this->normalizeSku($sku);
        if ($cleanSku === '') {
            return [
                'status' => self::MATCH_UNKNOWN,
                'kind' => null,
                'tipo' => null,
                'sku' => '',
                'model' => null,
                'reason' => 'SKU vacío.',
            ];
        }

        $llantas = Llanta::query()
            ->where('sku', $cleanSku)
            ->orderBy('id')
            ->get();

        $compuestos = ProductoCompuesto::query()
            ->where('sku', $cleanSku)
            ->orderBy('id')
            ->get();

        $totalMatches = $llantas->count() + $compuestos->count();

        if ($totalMatches === 0) {
            return [
                'status' => self::MATCH_UNKNOWN,
                'kind' => null,
                'tipo' => null,
                'sku' => $cleanSku,
                'model' => null,
                'reason' => 'SKU no existe en llantas ni producto_compuestos.',
            ];
        }

        if ($totalMatches > 1) {
            $sources = [];
            if ($llantas->isNotEmpty()) {
                $sources[] = sprintf('llantas(%d)', $llantas->count());
            }
            if ($compuestos->isNotEmpty()) {
                $sources[] = sprintf('producto_compuestos(%d)', $compuestos->count());
            }

            return [
                'status' => self::MATCH_AMBIGUOUS,
                'kind' => null,
                'tipo' => null,
                'sku' => $cleanSku,
                'model' => null,
                'reason' => 'SKU ambiguo en catálogo local: '.implode(' + ', $sources),
            ];
        }

        if ($compuestos->count() === 1) {
            /** @var ProductoCompuesto $compuesto */
            $compuesto = $compuestos->first();

            return [
                'status' => self::MATCH_EXACT,
                'kind' => self::KIND_COMPUESTO,
                'tipo' => (string) ($compuesto->tipo ?? ''),
                'sku' => $this->normalizeSku($compuesto->sku),
                'model' => $compuesto,
                'reason' => null,
            ];
        }

        /** @var Llanta $llanta */
        $llanta = $llantas->first();

        return [
            'status' => self::MATCH_EXACT,
            'kind' => self::KIND_LLANTA,
            'tipo' => 'individual',
            'sku' => $this->normalizeSku($llanta->sku),
            'model' => $llanta,
            'reason' => null,
        ];
    }

    /**
     * Analiza un payload de ítem de Mercado Libre para extraer su SKU
     * desde seller_custom_field y SELLER_SKU, detectando conflictos entre
     * el producto y sus variaciones.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *     status: string,
     *     sku: ?string,
     *     item_skus: list<string>,
     *     variation_skus: list<string>,
     *     reason: ?string
     * }
     */
    public function analyzeItemSku(array $item): array
    {
        $itemSkus = [];
        $customField = $this->normalizeSku($item['seller_custom_field'] ?? null);
        if ($customField !== '') {
            $itemSkus[] = $customField;
        }

        $attrSku = $this->extractAttributeValue((array) ($item['attributes'] ?? []), 'SELLER_SKU');
        if ($attrSku !== null && $attrSku !== '') {
            $itemSkus[] = $attrSku;
        }

        $itemCanonical = $this->uniqueCanonicalSkus($itemSkus);
        if (count($itemCanonical) > 1) {
            return [
                'status' => self::SKU_CONFLICT,
                'sku' => null,
                'item_skus' => array_values($itemCanonical),
                'variation_skus' => [],
                'reason' => 'Conflicto entre seller_custom_field y atributo SELLER_SKU del producto: '.implode(', ', array_values($itemCanonical)),
            ];
        }

        $variationSkus = [];
        foreach ((array) ($item['variations'] ?? []) as $variation) {
            if (! is_array($variation)) {
                continue;
            }

            $varCustom = $this->normalizeSku($variation['seller_custom_field'] ?? null);
            if ($varCustom !== '') {
                $variationSkus[] = $varCustom;
            }

            $varAttr = $this->extractAttributeValue((array) ($variation['attributes'] ?? []), 'SELLER_SKU');
            if ($varAttr !== null && $varAttr !== '') {
                $variationSkus[] = $varAttr;
            }

            $varComb = $this->extractAttributeValue((array) ($variation['attribute_combinations'] ?? []), 'SELLER_SKU');
            if ($varComb !== null && $varComb !== '') {
                $variationSkus[] = $varComb;
            }
        }

        $variationCanonical = $this->uniqueCanonicalSkus($variationSkus);

        if (count($variationCanonical) > 1) {
            return [
                'status' => self::SKU_VARIATION_CONFLICT,
                'sku' => null,
                'item_skus' => array_values($itemCanonical),
                'variation_skus' => array_values($variationCanonical),
                'reason' => 'Conflicto entre SKUs de variaciones: '.implode(', ', array_values($variationCanonical)),
            ];
        }

        $allCanonical = $this->uniqueCanonicalSkus(array_merge(array_values($itemCanonical), array_values($variationCanonical)));

        if (count($allCanonical) > 1) {
            return [
                'status' => self::SKU_VARIATION_CONFLICT,
                'sku' => null,
                'item_skus' => array_values($itemCanonical),
                'variation_skus' => array_values($variationCanonical),
                'reason' => 'Conflicto entre SKU del producto y SKU de variación: '.implode(', ', array_values($allCanonical)),
            ];
        }

        if ($allCanonical === []) {
            return [
                'status' => self::SKU_MISSING,
                'sku' => null,
                'item_skus' => [],
                'variation_skus' => [],
                'reason' => 'La publicación no tiene seller_custom_field ni atributo SELLER_SKU.',
            ];
        }

        return [
            'status' => self::SKU_OK,
            'sku' => array_values($allCanonical)[0],
            'item_skus' => array_values($itemCanonical),
            'variation_skus' => array_values($variationCanonical),
            'reason' => null,
        ];
    }

    /**
     * Valida que el seller_id del ítem coincida explícitamente con la cuenta propietaria.
     *
     * @param  array<string, mixed>  $item
     */
    public function sellerMatchesAccount(array $item, MeliAccount $account): bool
    {
        $remoteSellerId = trim((string) ($item['seller_id'] ?? ''));
        $accountSellerId = trim((string) ($account->meli_user_id ?? ''));

        if ($accountSellerId === '' || $remoteSellerId === '') {
            return false;
        }

        return $remoteSellerId === $accountSellerId;
    }

    /**
     * Inspecciona restricciones remotas y de propiedad del stock para un ítem.
     * Contempla FULL, multialmacén, variaciones, modelos User Product / catálogo y propiedad Inventory.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *     status: string,
     *     allows_put: bool,
     *     has_variations: bool,
     *     is_full: bool,
     *     is_multi_warehouse: bool,
     *     is_user_product_managed: bool,
     *     is_catalog_restricted: bool,
     *     inventory_owns_stock: bool,
     *     can_write_stock: bool,
     *     can_write_price: bool,
     *     stock_comparable: bool,
     *     reasons: list<string>
     * }
     */
    public function inspectRemoteRestrictions(array $item, MeliAccount $account, string $mlm): array
    {
        $status = strtolower(trim((string) ($item['status'] ?? '')));
        $allowsPut = MeliPublication::permiteActualizarPrecioStock($status);
        $variations = is_array($item['variations'] ?? null) ? $item['variations'] : [];
        $hasVariations = count($variations) > 0;

        $logisticType = strtolower(trim((string) data_get($item, 'shipping.logistic_type', '')));
        $tags = array_map(
            static fn ($tag): string => strtolower(trim((string) $tag)),
            (array) ($item['tags'] ?? []),
        );
        $subStatuses = array_map(
            static fn ($s): string => strtolower(trim((string) $s)),
            $this->normalizeSubStatus($item),
        );

        $isFull = $logisticType === 'fulfillment'
            || filled($item['inventory_id'] ?? null)
            || in_array('fulfillment', $tags, true);

        $warehouses = is_array($item['warehouses'] ?? null) ? $item['warehouses'] : [];
        $isMultiWarehouse = count($warehouses) > 1
            || in_array('multi_warehouse', $tags, true)
            || in_array('self_service_in', $tags, true);

        // Modelo User Product con stock gestionado fuera de PUT /items clásico (coexistencia, multialmacén o distribución por nodos).
        $isUserProductManaged = filled($item['user_product_id'] ?? null)
            && (
                $isFull
                || $isMultiWarehouse
                || in_array('user_product_listing', $tags, true)
                || (is_array($item['channels'] ?? null) && count((array) $item['channels']) > 1)
            );

        // Restricciones de catálogo o moderación que impiden edición segura.
        $isCatalogRestricted = in_array('not_yet_active', $tags, true)
            || in_array('forbidden', $subStatuses, true)
            || in_array('suspended', $subStatuses, true)
            || in_array('deleted', $subStatuses, true)
            || in_array('waiting_for_patch', $subStatuses, true);

        $inventoryOwnsStock = $this->stockOwnership->shouldSkipLegacyListing((int) $account->id, $mlm);

        $reasons = [];
        if (! $allowsPut) {
            $reasons[] = "Estado remoto '{$status}' no permite PUT de precio/stock.";
        }
        if ($isCatalogRestricted) {
            $reasons[] = 'Publicación con restricción/moderación activa en Mercado Libre.';
        }
        if ($hasVariations) {
            $reasons[] = 'La publicación tiene variaciones; se omite escritura top-level para evitar corrupción.';
        }
        if ($isFull) {
            $reasons[] = 'Publicación FULL (fulfillment/inventory_id): stock protegido.';
        }
        if ($isMultiWarehouse) {
            $reasons[] = 'Publicación multialmacén: stock protegido.';
        }
        if ($isUserProductManaged) {
            $reasons[] = 'Modelo User Product con stock gestionado externamente: stock protegido.';
        }
        if ($inventoryOwnsStock) {
            $reasons[] = 'Módulo Inventory es propietario del stock para esta publicación.';
        }

        $canWritePrice = $allowsPut && ! $isCatalogRestricted && ! $hasVariations;
        $canWriteStock = $allowsPut
            && ! $isCatalogRestricted
            && ! $hasVariations
            && ! $isFull
            && ! $isMultiWarehouse
            && ! $isUserProductManaged
            && ! $inventoryOwnsStock;

        // Diferenciar stock protegido, desconocido (no numérico) y comparable editable (P1-01).
        $stockState = 'protected';
        if ($canWriteStock) {
            $stockState = is_numeric($item['available_quantity'] ?? null) ? 'comparable' : 'unknown';
        }
        $stockComparable = $stockState === 'comparable';

        return [
            'status' => $status,
            'allows_put' => $allowsPut && ! $isCatalogRestricted,
            'has_variations' => $hasVariations,
            'is_full' => $isFull,
            'is_multi_warehouse' => $isMultiWarehouse,
            'is_user_product_managed' => $isUserProductManaged,
            'is_catalog_restricted' => $isCatalogRestricted,
            'inventory_owns_stock' => $inventoryOwnsStock,
            'can_write_stock' => $canWriteStock,
            'can_write_price' => $canWritePrice,
            'stock_comparable' => $stockComparable,
            'stock_state' => $stockState,
            'reasons' => $reasons,
        ];
    }

    /**
     * Protege pausas manuales: solo permite reactivar automáticamente si nuestro sync
     * registró previamente la pausa automática o si ML indica sub_status=out_of_stock.
     *
     * @param  array<string, mixed>  $remoteItem
     * @param  array<string, mixed>  $tireSyncMeta
     */
    public function isAutoReactivatablePause(array $remoteItem, array $tireSyncMeta): bool
    {
        if (($tireSyncMeta['paused_by_sync'] ?? false) === true) {
            return true;
        }

        $subStatuses = array_map(
            static fn ($s): string => strtolower(trim((string) $s)),
            $this->normalizeSubStatus($remoteItem),
        );

        return in_array('out_of_stock', $subStatuses, true);
    }

    /**
     * Verifica identidad del ítem, seller_id/SKU (si están presentes) y campos enviados en PUT /items/{mlm} antes de confirmar (P1-01).
     *
     * @param  array<string, mixed>  $sentPayload
     * @param  array<string, mixed>  $responseItem
     * @return array{verified: bool, mismatches: list<string>}
     */
    public function verifyPutResponse(
        array $sentPayload,
        array $responseItem,
        ?string $expectedMlm = null,
        ?MeliAccount $account = null,
        ?string $expectedSku = null,
    ): array {
        $mismatches = [];

        if ($expectedMlm !== null && $expectedMlm !== '') {
            $respId = strtoupper(trim((string) ($responseItem['id'] ?? '')));
            if ($respId !== strtoupper(trim($expectedMlm))) {
                $mismatches[] = sprintf('id esperado=%s recibido=%s', strtoupper(trim($expectedMlm)), $respId !== '' ? $respId : 'null');
            }
        }

        if ($account !== null && isset($responseItem['seller_id']) && trim((string) $responseItem['seller_id']) !== '') {
            if (! $this->sellerMatchesAccount($responseItem, $account)) {
                $mismatches[] = sprintf('seller_id esperado=%s recibido=%s', (string) $account->meli_user_id, (string) $responseItem['seller_id']);
            }
        }

        if ($expectedSku !== null && $expectedSku !== '') {
            $skuAnalysis = $this->analyzeItemSku($responseItem);
            if (in_array($skuAnalysis['status'], [self::SKU_CONFLICT, self::SKU_VARIATION_CONFLICT], true)) {
                $mismatches[] = 'SKU en conflicto en respuesta PUT';
            } elseif ($skuAnalysis['status'] === self::SKU_OK && $this->canonicalSku($skuAnalysis['sku']) !== $this->canonicalSku($expectedSku)) {
                $mismatches[] = sprintf('sku esperado=%s recibido=%s', $expectedSku, (string) $skuAnalysis['sku']);
            }
        }

        if (array_key_exists('price', $sentPayload)) {
            $respPrice = is_numeric($responseItem['price'] ?? null) ? round((float) $responseItem['price'], 2) : null;
            if ($respPrice === null || ! $this->pricesEqual($respPrice, (float) $sentPayload['price'])) {
                $mismatches[] = sprintf('price esperado=%.2f recibido=%s', (float) $sentPayload['price'], $respPrice === null ? 'null' : (string) $respPrice);
            }
        }

        if (array_key_exists('available_quantity', $sentPayload)) {
            $respQty = is_numeric($responseItem['available_quantity'] ?? null) ? (int) $responseItem['available_quantity'] : null;
            if ($respQty === null || $respQty !== (int) $sentPayload['available_quantity']) {
                $mismatches[] = sprintf('available_quantity esperado=%d recibido=%s', (int) $sentPayload['available_quantity'], $respQty === null ? 'null' : (string) $respQty);
            }
        }

        if (array_key_exists('status', $sentPayload)) {
            $respStatus = strtolower(trim((string) ($responseItem['status'] ?? '')));
            if ($respStatus !== strtolower(trim((string) $sentPayload['status']))) {
                $mismatches[] = sprintf('status esperado=%s recibido=%s', (string) $sentPayload['status'], $respStatus !== '' ? $respStatus : 'null');
            }
        }

        return [
            'verified' => $mismatches === [],
            'mismatches' => $mismatches,
        ];
    }

    /**
     * Extrae la metadata persistente `raw['tire_sync']`.
     *
     * @param  array<string, mixed>|null  $raw
     * @return array<string, mixed>
     */
    public function extractTireSyncMeta(?array $raw): array
    {
        if (! is_array($raw) || ! is_array($raw['tire_sync'] ?? null)) {
            return [];
        }

        return $raw['tire_sync'];
    }

    /**
     * Construye el payload `raw` durante el descubrimiento: actualiza observación remota
     * (`discovered_at`, `observed_at`) SIN borrar ni falsificar la confirmación de stock/precio.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $existingRaw
     * @return array<string, mixed>
     */
    public function buildDiscoveryRaw(array $item, ?array $existingRaw, string $source): array
    {
        $existingMeta = $this->extractTireSyncMeta($existingRaw);
        $now = now()->toDateTimeString();

        $tireSync = [
            ...$existingMeta,
            'discovered_at' => $now,
            'observed_at' => $now,
            'source' => $source,
            // Nunca marcar como confirmado durante descubrimiento; conservar estado previo o dejar pendiente.
            'confirmation_state' => $existingMeta['confirmation_state'] ?? self::CONFIRMATION_PENDING,
        ];

        return $this->assembleRaw($item, $existingRaw, $tireSync);
    }

    /**
     * Construye el payload `raw` tras confirmar stock/precio/estado en Mercado Libre.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $existingRaw
     * @param  array<string, mixed>  $confirmationFields
     * @return array<string, mixed>
     */
    public function buildConfirmedSyncRaw(array $item, ?array $existingRaw, string $source, array $confirmationFields): array
    {
        $existingMeta = $this->extractTireSyncMeta($existingRaw);
        $now = now()->toDateTimeString();

        $tireSync = [
            ...$existingMeta,
            ...$confirmationFields,
            'observed_at' => $now,
            'synced_at' => $now,
            'source' => $source,
            'confirmation_state' => self::CONFIRMATION_CONFIRMED,
            'confirmed_at' => $now,
            'retry_pending' => false,
            'last_error' => null,
            'last_error_at' => null,
        ];

        return $this->assembleRaw($item, $existingRaw, $tireSync);
    }

    /**
     * Construye el payload `raw` cuando falla una escritura o la verificación de respuesta PUT.
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $existingRaw
     * @return array<string, mixed>
     */
    public function buildFailedSyncRaw(
        array $item,
        ?array $existingRaw,
        string $source,
        string $state,
        string $errorMessage,
    ): array {
        $existingMeta = $this->extractTireSyncMeta($existingRaw);
        $now = now()->toDateTimeString();

        $tireSync = [
            ...$existingMeta,
            'observed_at' => $now,
            'source' => $source,
            'confirmation_state' => $state,
            'retry_pending' => true,
            'last_error' => mb_substr($errorMessage, 0, 500),
            'last_error_at' => $now,
        ];

        return $this->assembleRaw($item, $existingRaw, $tireSync);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $existingRaw
     * @param  array<string, mixed>  $tireSync
     * @return array<string, mixed>
     */
    private function assembleRaw(array $item, ?array $existingRaw, array $tireSync): array
    {
        $oldRaw = is_array($existingRaw) ? $existingRaw : [];
        $metadata = [];

        foreach (['metrics', 'moderations', 'visits', 'conversion', 'deleted_from_panel_at', 'copied_from_mlm', 'account_catalog_sync'] as $key) {
            if (array_key_exists($key, $oldRaw)) {
                $metadata[$key] = $oldRaw[$key];
            }
        }

        return [
            'item' => $item,
            ...$metadata,
            'tire_sync' => $tireSync,
        ];
    }

    public function pricesEqual(float $a, float $b): bool
    {
        return (int) round($a * 100 + 1e-9) === (int) round($b * 100 + 1e-9);
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<string>
     */
    public function normalizeSubStatus(array $item): array
    {
        $subStatus = $item['sub_status'] ?? null;
        if (is_string($subStatus) && trim($subStatus) !== '') {
            return [trim($subStatus)];
        }

        if (! is_array($subStatus)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $subStatus),
            static fn (string $v): bool => $v !== '',
        ));
    }

    /**
     * @param  array<int, mixed>  $attributes
     */
    private function extractAttributeValue(array $attributes, string $attributeId): ?string
    {
        $target = strtoupper($attributeId);
        foreach ($attributes as $attribute) {
            if (! is_array($attribute)) {
                continue;
            }
            if (strtoupper(trim((string) ($attribute['id'] ?? ''))) !== $target) {
                continue;
            }

            $value = $attribute['value_name'] ?? $attribute['value_id'] ?? null;
            $clean = $this->normalizeSku($value !== null ? (string) $value : null);
            if ($clean !== '') {
                return $clean;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $skus
     * @return array<string, string>
     */
    private function uniqueCanonicalSkus(array $skus): array
    {
        $map = [];
        foreach ($skus as $sku) {
            $clean = $this->normalizeSku($sku);
            if ($clean === '') {
                continue;
            }
            $key = $this->canonicalSku($clean);
            if (! array_key_exists($key, $map)) {
                $map[$key] = $clean;
            }
        }

        return $map;
    }
}
