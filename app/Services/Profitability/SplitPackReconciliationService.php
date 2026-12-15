<?php

declare(strict_types=1);

namespace App\Services\Profitability;

use App\Models\MeliOrder;
use Illuminate\Support\Collection;

/**
 * PASO 5.10.4 / 5.10.4-A — Tratamiento económico endurecido de paquetes divididos (pack_splitted)
 * y cancelaciones sin evidencia de adquisición automática.
 *
 * Garantías:
 * - P0-01: Valida artículos materializados, cantidades declaradas vs reales y conservación por SKU;
 *   en multi-SKU exige desglose histórico de costos por SKU o rechaza la asignación.
 * - P0-02: Pre-valida el conjunto completo de relaciones; rechaza TODAS las relaciones que
 *   reclamen el mismo original o sucesor, ciclos y cadenas original+sucesor.
 * - P0-03: Exige cancelación real `pack_splitted` en el original y estado comercial `paid` en
 *   sucesores; distingue sucesores con devolución posterior conservando sus obligaciones.
 * - P1-01: Exige `approved === true` e `invoice_verified` estrictamente booleanos (rechaza `"false"`),
 *   y exige `invoice_reference` no vacío cuando `invoice_verified === true`.
 * - P1-02: Estructura explícita `additional_purchase_evidence` (`pending_verification` por defecto,
 *   `no_additional_purchase_confirmed`, `additional_purchase_confirmed`) con aprobación y referencia.
 */
class SplitPackReconciliationService
{
    public const CANCEL_CODE_PACK_SPLITTED = 'pack_splitted';

    public const TYPE_ADMIN_SPLIT_LINKED = 'administrative_split_pack_linked';

    public const TYPE_ADMIN_SPLIT_PENDING = 'administrative_split_pack_pending_link';

    public const TYPE_CANCELLATION_NO_PURCHASE = 'cancellation_without_confirmed_purchase';

    public const TYPE_PHYSICAL_RETURN_PENDING = 'physical_return_pending';

    public const TYPE_CONFIRMED_LOSS = 'confirmed_loss';

    public const TYPE_PENDING_FINANCIAL = 'pending_financial_resolution';

    public const TYPE_CANCELLATION_WITHOUT_PROVEN_LOSS = 'cancellations_without_proven_loss';

    public const TYPE_RESOLVED_WITHOUT_LOSS = 'resolved_without_loss';

    public const ADDITIONAL_PURCHASE_PENDING = 'pending_verification';

    public const ADDITIONAL_PURCHASE_NONE_CONFIRMED = 'no_additional_purchase_confirmed';

    public const ADDITIONAL_PURCHASE_CONFIRMED = 'additional_purchase_confirmed';

    public function extractCancelDetailCode(MeliOrder $order): ?string
    {
        $raw = is_array($order->raw) ? $order->raw : [];
        $code = data_get($raw, 'cancel_detail.code');
        if (! is_string($code)) {
            return null;
        }

        $normalized = strtolower(trim($code));

        return $normalized !== '' ? $normalized : null;
    }

    public function isPackSplittedOrder(MeliOrder $order): bool
    {
        return $this->extractCancelDetailCode($order) === self::CANCEL_CODE_PACK_SPLITTED;
    }

    public function isAdministrativelyCancelledPackSplit(MeliOrder $order): bool
    {
        $status = strtolower(trim((string) $order->status));

        return in_array($status, ['cancelled', 'canceled'], true)
            && $this->isPackSplittedOrder($order);
    }

    public function hasNoAutomaticPurchaseEvidence(MeliOrder $order, string $channel): bool
    {
        if ($channel === 'syscom') {
            return ! filled($order->syscom_order_folio)
                && $order->syscom_order_synced_at === null
                && empty($order->syscom_order_raw);
        }

        return false;
    }

    /**
     * Distribuye un costo histórico entero en centavos entre sucesoras según sus unidades,
     * preservando exactamente la suma total (residuo determinístico por order_id ascendente).
     *
     * @param  list<array{order_id: string, units: int}>  $successors
     * @return array<string, int> Mapa order_id => allocated_cost_cents
     */
    public function allocateCostInCents(int $originalCostCents, array $successors): array
    {
        if ($originalCostCents < 0 || $successors === []) {
            return [];
        }

        $sorted = $successors;
        usort($sorted, static fn (array $a, array $b): int => strcmp((string) $a['order_id'], (string) $b['order_id']));

        $totalUnits = 0;
        foreach ($sorted as $s) {
            $units = (int) ($s['units'] ?? 0);
            if ($units <= 0) {
                return [];
            }
            $totalUnits += $units;
        }

        if ($totalUnits <= 0) {
            return [];
        }

        $allocated = [];
        $sumAllocated = 0;
        foreach ($sorted as $s) {
            $oid = (string) $s['order_id'];
            $units = (int) $s['units'];
            $share = intdiv($originalCostCents * $units, $totalUnits);
            $allocated[$oid] = $share;
            $sumAllocated += $share;
        }

        $remainder = $originalCostCents - $sumAllocated;
        $keys = array_keys($allocated);
        $i = 0;
        while ($remainder > 0 && $keys !== []) {
            $allocated[$keys[$i % count($keys)]]++;
            $remainder--;
            $i++;
        }

        return $allocated;
    }

    /**
     * Evalúa el conjunto completo de relaciones aprobadas con pre-validación global de conflictos/ciclos,
     * validación estricta de tipos booleanos, conservación exacta de SKU/cantidades y evidencia de compras adicionales.
     *
     * @param  Collection<int, MeliOrder>  $orders
     * @param  callable(MeliOrder): ?int  $resolveHistoricalCostCents
     * @param  list<array<string, mixed>>|null  $approvedRelationsOverride
     * @return array{
     *     linked_originals: array<string, array<string, mixed>>,
     *     linked_successors: array<string, array<string, mixed>>,
     *     rejected_relations: list<array{original_order_id: string, reason: string}>
     * }
     */
    public function buildApprovedLinkMap(
        Collection $orders,
        callable $resolveHistoricalCostCents,
        ?array $approvedRelationsOverride = null,
    ): array {
        $relations = $approvedRelationsOverride ?? config('profitability.approved_split_pack_relations', []);
        if (! is_array($relations) || $relations === []) {
            return [
                'linked_originals' => [],
                'linked_successors' => [],
                'rejected_relations' => [],
            ];
        }

        /** @var array<string, MeliOrder> $ordersByKey */
        $ordersByKey = [];
        foreach ($orders as $order) {
            $accId = (int) ($order->meli_account_id ?? 0);
            $oid = trim((string) ($order->order_id ?? ''));
            if ($accId > 0 && $oid !== '') {
                $ordersByKey[$accId.':'.$oid] = $order;
            }
        }

        // PASS 1 (P0-02 + P1-01): Pre-validar el conjunto completo para detectar conflictos,
        // ciclos y cadenas ANTES de aceptar ninguna relación (nunca "first-wins").
        $originalClaimCounts = [];
        $successorClaimCounts = [];
        $allOriginalKeys = [];
        $allSuccessorKeys = [];
        $preValidated = [];
        $rejected = [];

        foreach ($relations as $idx => $rel) {
            if (! is_array($rel)) {
                $rejected[] = ['original_order_id' => '', 'reason' => 'invalid_relation_entry'];

                continue;
            }

            $origOrderId = trim((string) ($rel['original_order_id'] ?? ''));

            // P1-01: Aprobación estricta booleana (jamás convertir "false" o 1 a true)
            if (($rel['approved'] ?? null) !== true) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'relation_not_strictly_approved'];

                continue;
            }

            // P1-01: invoice_verified estrictamente booleano y con referencia documental cuando es true
            $invoiceVerifiedRaw = $rel['invoice_verified'] ?? false;
            if (! is_bool($invoiceVerifiedRaw)) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'invalid_invoice_verified_type'];

                continue;
            }
            $invoiceRef = is_string($rel['invoice_reference'] ?? null) ? trim((string) $rel['invoice_reference']) : '';
            if ($invoiceVerifiedRaw === true && $invoiceRef === '') {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'invoice_verified_missing_reference'];

                continue;
            }

            $relAccountId = (isset($rel['meli_account_id']) && is_int($rel['meli_account_id']) && $rel['meli_account_id'] > 0)
                ? $rel['meli_account_id']
                : ((isset($rel['meli_account_id']) && is_string($rel['meli_account_id']) && ctype_digit($rel['meli_account_id']) && (int) $rel['meli_account_id'] > 0)
                    ? (int) $rel['meli_account_id']
                    : 0);

            $rawSuccessors = is_array($rel['successors'] ?? null) ? $rel['successors'] : [];
            if ($relAccountId <= 0 || $origOrderId === '' || $rawSuccessors === []) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'incomplete_relation_definition'];

                continue;
            }

            $origKey = $relAccountId.':'.$origOrderId;
            $succKeysInThisRel = [];
            $hasInternalDup = false;
            $hasSelfLoop = false;
            $invalidSucc = false;

            foreach ($rawSuccessors as $s) {
                if (! is_array($s)) {
                    $invalidSucc = true;
                    break;
                }
                $sid = trim((string) ($s['order_id'] ?? ''));
                $units = is_int($s['units'] ?? null) ? $s['units'] : (ctype_digit((string) ($s['units'] ?? '')) ? (int) $s['units'] : 0);
                if ($sid === '' || $units <= 0) {
                    $invalidSucc = true;
                    break;
                }
                if ($sid === $origOrderId) {
                    $hasSelfLoop = true;
                }
                $sKey = $relAccountId.':'.$sid;
                if (isset($succKeysInThisRel[$sKey])) {
                    $hasInternalDup = true;
                }
                $succKeysInThisRel[$sKey] = true;
            }

            if ($invalidSucc) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'invalid_successor_units_or_id'];

                continue;
            }
            if ($hasSelfLoop) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_circular_or_chained_split'];

                continue;
            }
            if ($hasInternalDup) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_duplicate_successor_conflict'];

                continue;
            }

            $originalClaimCounts[$origKey] = ($originalClaimCounts[$origKey] ?? 0) + 1;
            $allOriginalKeys[$origKey] = true;
            foreach (array_keys($succKeysInThisRel) as $sKey) {
                $successorClaimCounts[$sKey] = ($successorClaimCounts[$sKey] ?? 0) + 1;
                $allSuccessorKeys[$sKey] = true;
            }

            $preValidated[$idx] = [
                'account_id' => $relAccountId,
                'original_order_id' => $origOrderId,
                'orig_key' => $origKey,
                'invoice_verified' => $invoiceVerifiedRaw,
                'invoice_reference' => $invoiceRef !== '' ? $invoiceRef : null,
                'raw_successors' => $rawSuccessors,
                'succ_keys' => array_keys($succKeysInThisRel),
            ];
        }

        // PASS 2: Evaluar cada relación pre-validada rechazando TODOS los conflictos globales,
        // cadenas/ciclos, estados comerciales inválidos y divergencias de SKU/cantidades.
        $linkedOriginals = [];
        $linkedSuccessors = [];

        foreach ($preValidated as $rel) {
            $relAccountId = $rel['account_id'];
            $origOrderId = $rel['original_order_id'];
            $origKey = $rel['orig_key'];

            // P0-02: Rechazar TODAS las relaciones que reclamen el mismo original o sucesor
            if (($originalClaimCounts[$origKey] ?? 0) > 1) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_duplicate_original_conflict'];

                continue;
            }

            $conflictingSuccessor = false;
            $chainedOrCircular = isset($allSuccessorKeys[$origKey]);
            foreach ($rel['succ_keys'] as $sKey) {
                if (($successorClaimCounts[$sKey] ?? 0) > 1) {
                    $conflictingSuccessor = true;
                }
                if (isset($allOriginalKeys[$sKey])) {
                    $chainedOrCircular = true;
                }
            }

            if ($conflictingSuccessor) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_duplicate_successor_conflict'];

                continue;
            }
            if ($chainedOrCircular) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_circular_or_chained_split'];

                continue;
            }

            $origOrder = $ordersByKey[$origKey] ?? null;
            if ($origOrder === null) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'original_not_in_account_scope'];

                continue;
            }

            // P0-03: Original debe estar realmente cancelado en ML y con code=pack_splitted
            if (! $this->isAdministrativelyCancelledPackSplit($origOrder)) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'original_not_cancelled_pack_splitted'];

                continue;
            }

            // P0-01: Original debe tener artículos materializados con SKUs y cantidades válidas
            $origSkuMap = $this->extractMaterializedSkuQtyMap($origOrder);
            if ($origSkuMap === null) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'original_missing_materialized_items'];

                continue;
            }

            $validSuccessors = [];
            $summedSuccSkuMap = [];
            $validationError = null;

            foreach ($rel['raw_successors'] as $succDef) {
                $succOrderId = trim((string) ($succDef['order_id'] ?? ''));
                $declaredUnits = (int) ($succDef['units'] ?? 0);
                $succKey = $relAccountId.':'.$succOrderId;
                $succOrder = $ordersByKey[$succKey] ?? null;

                if ($succOrder === null) {
                    $validationError = 'successor_missing_or_cross_account';
                    break;
                }

                // P0-03: Exigir estado comercial estrictamente `paid` en sucesores
                if (strtolower(trim((string) $succOrder->status)) !== 'paid') {
                    $validationError = 'successor_not_paid';
                    break;
                }

                // P0-01: Sucesor debe tener artículos materializados y cantidad real === cantidad declarada
                $succSkuMap = $this->extractMaterializedSkuQtyMap($succOrder);
                if ($succSkuMap === null) {
                    $validationError = 'successor_missing_materialized_items';
                    break;
                }
                $actualSuccUnits = array_sum($succSkuMap);
                if ($actualSuccUnits !== $declaredUnits) {
                    $validationError = 'successor_declared_units_mismatch';
                    break;
                }

                foreach ($succSkuMap as $sku => $qty) {
                    $summedSuccSkuMap[$sku] = ($summedSuccSkuMap[$sku] ?? 0) + $qty;
                }

                $validSuccessors[] = [
                    'order_id' => $succOrderId,
                    'units' => $actualSuccUnits,
                    'sku_map' => $succSkuMap,
                    'order' => $succOrder,
                    'key' => $succKey,
                    'additional_purchase_evidence' => is_array($succDef['additional_purchase_evidence'] ?? null)
                        ? $succDef['additional_purchase_evidence']
                        : null,
                ];
            }

            if ($validationError !== null) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => $validationError];

                continue;
            }

            // P0-01: Conservación exacta de cantidades POR SKU entre original y sucesores
            ksort($origSkuMap);
            ksort($summedSuccSkuMap);
            if ($origSkuMap !== $summedSuccSkuMap) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_sku_or_qty_mismatch'];

                continue;
            }

            $originalCostCents = $resolveHistoricalCostCents($origOrder);
            if ($originalCostCents === null || $originalCostCents <= 0) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'missing_original_historical_cost'];

                continue;
            }

            // P0-01: Distribución exacta en centavos (single-SKU o multi-SKU con desglose histórico verificable)
            $allocatedMap = $this->allocateOriginalCostAcrossSuccessors(
                origOrder: $origOrder,
                originalCostCents: $originalCostCents,
                origSkuMap: $origSkuMap,
                validSuccessors: $validSuccessors,
            );
            if ($allocatedMap === null || array_sum($allocatedMap) !== $originalCostCents) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_multi_sku_missing_unit_costs'];

                continue;
            }

            $origFolio = trim((string) ($origOrder->syscom_order_folio ?? ''));
            $totalOrigUnits = array_sum($origSkuMap);
            $successorOrderIds = [];

            foreach ($validSuccessors as $s) {
                /** @var MeliOrder $succOrder */
                $succOrder = $s['order'];
                $succKey = $s['key'];
                $succOrderId = $s['order_id'];
                $allocatedCents = $allocatedMap[$succOrderId];
                $localRegisteredCents = $resolveHistoricalCostCents($succOrder);
                $succFolio = trim((string) ($succOrder->syscom_order_folio ?? ''));

                $hasDistinctSuccessorFolio = $succFolio !== '' && ($origFolio === '' || $succFolio !== $origFolio);
                $costDiffCents = $localRegisteredCents !== null ? ($allocatedCents - $localRegisteredCents) : null;

                // P1-02: Resolución explícita y documentada de posible compra adicional
                $addPurchase = $this->resolveAdditionalPurchaseEvidence(
                    hasDistinctSuccessorFolio: $hasDistinctSuccessorFolio,
                    evidenceDef: $s['additional_purchase_evidence'],
                );

                $successorOrderIds[] = $succOrderId;
                $linkedSuccessors[$succKey] = [
                    'original_order_id' => $origOrderId,
                    'meli_account_id' => $relAccountId,
                    'allocated_units' => $s['units'],
                    'total_original_units' => $totalOrigUnits,
                    'original_cost_cents' => $originalCostCents,
                    'allocated_cost_cents' => $allocatedCents,
                    'local_registered_cost_cents' => $localRegisteredCents,
                    'cost_difference_cents' => $costDiffCents,
                    'original_syscom_folio' => $origFolio !== '' ? $origFolio : null,
                    'successor_syscom_folio' => $succFolio !== '' ? $succFolio : null,
                    'has_distinct_successor_folio' => $hasDistinctSuccessorFolio,
                    'possible_duplicate_purchase' => $addPurchase['possible_duplicate_purchase'],
                    'additional_purchase_status' => $addPurchase['status'],
                    'additional_purchase_reference' => $addPurchase['reference'],
                    'additional_purchase_confirmed' => $addPurchase['status'] === self::ADDITIONAL_PURCHASE_CONFIRMED,
                    'invoice_verified' => $rel['invoice_verified'],
                    'invoice_reference' => $rel['invoice_reference'],
                ];
            }

            $linkedOriginals[$origKey] = [
                'original_order_id' => $origOrderId,
                'meli_account_id' => $relAccountId,
                'successor_order_ids' => $successorOrderIds,
                'original_cost_cents' => $originalCostCents,
                'invoice_verified' => $rel['invoice_verified'],
                'invoice_reference' => $rel['invoice_reference'],
            ];
        }

        return [
            'linked_originals' => $linkedOriginals,
            'linked_successors' => $linkedSuccessors,
            'rejected_relations' => $rejected,
        ];
    }

    /**
     * Extrae mapa SKU normalizado => cantidad total desde artículos materializados.
     * Devuelve null si no hay artículos materializados o si algún SKU/cantidad es inválido.
     *
     * @return array<string, int>|null
     */
    private function extractMaterializedSkuQtyMap(MeliOrder $order): ?array
    {
        if (! $order->relationLoaded('items')) {
            $order->load('items:id,meli_order_id,item_id,sku,title,quantity,unit_price');
        }

        if ($order->items->isEmpty()) {
            return null;
        }

        $map = [];
        foreach ($order->items as $item) {
            $sku = strtoupper(trim((string) ($item->sku ?? '')));
            $qty = (int) ($item->quantity ?? 0);
            if ($sku === '' || $qty <= 0) {
                return null;
            }
            $map[$sku] = ($map[$sku] ?? 0) + $qty;
        }

        return $map !== [] ? $map : null;
    }

    /**
     * P0-01: Distribuye costo histórico original entre sucesores.
     * - Si es mono-SKU: distribución exacta en centavos por unidades.
     * - Si es multi-SKU: exige desglose histórico de costo por SKU en `syscom_order_raw.productos`
     *   que cuadre exactamente con `$originalCostCents`; de lo contrario devuelve null (rechaza).
     *
     * @param  array<string, int>  $origSkuMap
     * @param  list<array<string, mixed>>  $validSuccessors
     * @return array<string, int>|null
     */
    private function allocateOriginalCostAcrossSuccessors(
        MeliOrder $origOrder,
        int $originalCostCents,
        array $origSkuMap,
        array $validSuccessors,
    ): ?array {
        if (count($origSkuMap) === 1) {
            $allocInput = array_map(
                static fn (array $s): array => ['order_id' => (string) $s['order_id'], 'units' => (int) $s['units']],
                $validSuccessors
            );
            $alloc = $this->allocateCostInCents($originalCostCents, $allocInput);

            return $alloc !== [] ? $alloc : null;
        }

        // Multi-SKU: extraer costo histórico exacto por SKU desde syscom_order_raw.productos
        $rawSys = is_array($origOrder->syscom_order_raw) ? $origOrder->syscom_order_raw : [];
        $productos = is_array($rawSys['productos'] ?? null) ? $rawSys['productos'] : [];
        if ($productos === []) {
            return null;
        }

        $skuTotalCents = [];
        foreach ($productos as $prod) {
            if (! is_array($prod)) {
                continue;
            }
            $modelo = strtoupper(trim((string) ($prod['modelo'] ?? $prod['sku'] ?? '')));
            if ($modelo === '') {
                continue;
            }
            $matchedSku = null;
            if (isset($origSkuMap[$modelo])) {
                $matchedSku = $modelo;
            } elseif (isset($origSkuMap['SYSCOM-'.$modelo])) {
                $matchedSku = 'SYSCOM-'.$modelo;
            }
            if ($matchedSku === null) {
                continue;
            }

            $importe = $prod['importe'] ?? null;
            if (is_numeric($importe) && (float) $importe > 0) {
                $skuTotalCents[$matchedSku] = ($skuTotalCents[$matchedSku] ?? 0) + (int) round(((float) $importe) * 100);
            } else {
                $unitPrice = $prod['precio_unitario'] ?? $prod['precio'] ?? null;
                $cant = max(1, (int) ($prod['cantidad'] ?? 1));
                if (is_numeric($unitPrice) && (float) $unitPrice > 0) {
                    $skuTotalCents[$matchedSku] = ($skuTotalCents[$matchedSku] ?? 0) + (int) round(((float) $unitPrice) * $cant * 100);
                }
            }
        }

        // Verificar que todos los SKUs tienen costo histórico y la suma cuadra exactamente con el total histórico
        foreach (array_keys($origSkuMap) as $sku) {
            if (! isset($skuTotalCents[$sku]) || $skuTotalCents[$sku] <= 0) {
                return null;
            }
        }
        if (array_sum($skuTotalCents) !== $originalCostCents) {
            return null;
        }

        $finalAlloc = [];
        foreach ($validSuccessors as $s) {
            $finalAlloc[(string) $s['order_id']] = 0;
        }

        foreach ($origSkuMap as $sku => $origQty) {
            $skuHolders = [];
            foreach ($validSuccessors as $s) {
                $qtyInSucc = (int) ($s['sku_map'][$sku] ?? 0);
                if ($qtyInSucc > 0) {
                    $skuHolders[] = ['order_id' => (string) $s['order_id'], 'units' => $qtyInSucc];
                }
            }
            $skuAlloc = $this->allocateCostInCents($skuTotalCents[$sku], $skuHolders);
            if ($skuAlloc === [] || array_sum($skuAlloc) !== $skuTotalCents[$sku]) {
                return null;
            }
            foreach ($skuAlloc as $oid => $cents) {
                $finalAlloc[$oid] += $cents;
            }
        }

        return $finalAlloc;
    }

    /**
     * P1-02: Resuelve la evidencia documental de posible compra adicional en un sucesor.
     *
     * @param  array<string, mixed>|null  $evidenceDef
     * @return array{status: string, reference: ?string, possible_duplicate_purchase: bool}
     */
    private function resolveAdditionalPurchaseEvidence(bool $hasDistinctSuccessorFolio, ?array $evidenceDef): array
    {
        if (! $hasDistinctSuccessorFolio && $evidenceDef === null) {
            return [
                'status' => self::ADDITIONAL_PURCHASE_NONE_CONFIRMED,
                'reference' => null,
                'possible_duplicate_purchase' => false,
            ];
        }

        if ($evidenceDef === null) {
            return [
                'status' => self::ADDITIONAL_PURCHASE_PENDING,
                'reference' => null,
                'possible_duplicate_purchase' => true,
            ];
        }

        $rawStatus = is_string($evidenceDef['status'] ?? null) ? strtolower(trim((string) $evidenceDef['status'])) : self::ADDITIONAL_PURCHASE_PENDING;
        $strictApproved = ($evidenceDef['approved'] ?? null) === true;
        $reference = is_string($evidenceDef['reference'] ?? null) ? trim((string) $evidenceDef['reference']) : '';

        if ($rawStatus === self::ADDITIONAL_PURCHASE_NONE_CONFIRMED && $strictApproved && $reference !== '') {
            return [
                'status' => self::ADDITIONAL_PURCHASE_NONE_CONFIRMED,
                'reference' => $reference,
                'possible_duplicate_purchase' => false,
            ];
        }

        if ($rawStatus === self::ADDITIONAL_PURCHASE_CONFIRMED && $strictApproved && $reference !== '') {
            return [
                'status' => self::ADDITIONAL_PURCHASE_CONFIRMED,
                'reference' => $reference,
                'possible_duplicate_purchase' => true,
            ];
        }

        // Cualquier estado incompleto, sin aprobación estricta o sin referencia documental permanece pending_verification
        return [
            'status' => self::ADDITIONAL_PURCHASE_PENDING,
            'reference' => $reference !== '' ? $reference : null,
            'possible_duplicate_purchase' => true,
        ];
    }

    public function labelForEconomicCancellationType(?string $type): string
    {
        return match ($type) {
            self::TYPE_ADMIN_SPLIT_LINKED => 'Cancelación administrativa por división (vinculada)',
            self::TYPE_ADMIN_SPLIT_PENDING => 'División de paquete pendiente de vinculación',
            self::TYPE_CANCELLATION_NO_PURCHASE => 'Cancelación sin adquisición comprobada',
            self::TYPE_PHYSICAL_RETURN_PENDING => 'Devolución física pendiente',
            self::TYPE_CONFIRMED_LOSS => 'Pérdida confirmada',
            self::TYPE_PENDING_FINANCIAL => 'Pendiente resolución financiera',
            self::TYPE_CANCELLATION_WITHOUT_PROVEN_LOSS => 'Cancelación con compra registrada (sin pérdida comprobada)',
            self::TYPE_RESOLVED_WITHOUT_LOSS => 'Resuelta sin pérdida',
            default => '—',
        };
    }
}
