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

    /**
     * Normaliza un SKU para comparaciones exactas sin espacios sobrantes.
     */
    public function normalizeSku(?string $sku): string
    {
        return trim((string) $sku);
    }

    /**
     * Clave canónica en mayúsculas para detectar colisiones y búsquedas.
     */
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
     * Valida que el seller_id del ítem coincida con la cuenta propietaria.
     *
     * @param  array<string, mixed>  $item
     */
    public function sellerMatchesAccount(array $item, MeliAccount $account): bool
    {
        $remoteSellerId = trim((string) ($item['seller_id'] ?? ''));
        $accountSellerId = trim((string) ($account->meli_user_id ?? ''));

        if ($accountSellerId === '') {
            return false;
        }

        // Si ML omitió seller_id en un payload parcial, solo aceptamos si está ausente? No: exigimos seller_id explícito.
        if ($remoteSellerId === '') {
            return false;
        }

        return $remoteSellerId === $accountSellerId;
    }

    /**
     * Inspecciona restricciones remotas y de propiedad del stock para un ítem.
     *
     * @param  array<string, mixed>  $item
     * @return array{
     *     status: string,
     *     allows_put: bool,
     *     has_variations: bool,
     *     is_full: bool,
     *     is_multi_warehouse: bool,
     *     inventory_owns_stock: bool,
     *     can_write_stock: bool,
     *     can_write_price: bool,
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

        $isFull = $logisticType === 'fulfillment'
            || filled($item['inventory_id'] ?? null)
            || in_array('fulfillment', $tags, true);

        $warehouses = is_array($item['warehouses'] ?? null) ? $item['warehouses'] : [];
        $isMultiWarehouse = count($warehouses) > 1
            || in_array('multi_warehouse', $tags, true)
            || in_array('self_service_in', $tags, true);

        $inventoryOwnsStock = $this->stockOwnership->shouldSkipLegacyListing((int) $account->id, $mlm);

        $reasons = [];
        if (! $allowsPut) {
            $reasons[] = "Estado remoto '{$status}' no permite PUT de precio/stock.";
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
        if ($inventoryOwnsStock) {
            $reasons[] = 'Módulo Inventory es propietario del stock para esta publicación.';
        }

        $canWritePrice = $allowsPut && ! $hasVariations;
        $canWriteStock = $allowsPut && ! $hasVariations && ! $isFull && ! $isMultiWarehouse && ! $inventoryOwnsStock;

        return [
            'status' => $status,
            'allows_put' => $allowsPut,
            'has_variations' => $hasVariations,
            'is_full' => $isFull,
            'is_multi_warehouse' => $isMultiWarehouse,
            'inventory_owns_stock' => $inventoryOwnsStock,
            'can_write_stock' => $canWriteStock,
            'can_write_price' => $canWritePrice,
            'reasons' => $reasons,
        ];
    }

    /**
     * Compara dos precios con tolerancia de centavos.
     */
    public function pricesEqual(float $a, float $b): bool
    {
        return (int) round($a * 100 + 1e-9) === (int) round($b * 100 + 1e-9);
    }

    /**
     * Normaliza sub_status de ML para persistir en meli_publications.
     *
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
     * Construye el payload `raw` preservando metadatos previos del panel (metrics, moderations, etc.).
     *
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>|null  $existingRaw
     * @return array<string, mixed>
     */
    public function buildPublicationRaw(array $item, ?array $existingRaw, string $source): array
    {
        $oldRaw = is_array($existingRaw) ? $existingRaw : [];
        $metadata = [];

        foreach (['metrics', 'moderations', 'visits', 'conversion', 'deleted_from_panel_at', 'copied_from_mlm'] as $key) {
            if (array_key_exists($key, $oldRaw)) {
                $metadata[$key] = $oldRaw[$key];
            }
        }

        return [
            'item' => $item,
            ...$metadata,
            'tire_sync' => [
                'synced_at' => now()->toDateTimeString(),
                'source' => $source,
            ],
        ];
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
