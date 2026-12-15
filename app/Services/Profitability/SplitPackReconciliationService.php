<?php

declare(strict_types=1);

namespace App\Services\Profitability;

use App\Models\MeliOrder;
use Illuminate\Support\Collection;

/**
 * PASO 5.10.4 — Tratamiento económico de paquetes divididos (pack_splitted) y
 * cancelaciones sin evidencia de adquisición automática.
 *
 * Reglas estrictas:
 * - Reconoce `raw.cancel_detail.code === 'pack_splitted'` como cancelación administrativa,
 *   nunca como devolución física automática.
 * - JAMÁS vincula órdenes originales con sucesoras de forma automática por SKU, cantidad, fecha o importe.
 * - Solo reconcilia costos entre orden original y sucesoras cuando existe una relación explícita
 *   y aprobada (`approved === true`), dentro de la misma cuenta ML y sin ambigüedad.
 * - Distribuye costos históricos en centavos preservando exactamente el total original.
 * - Detecta posibles compras adicionales (folios sucesores distintos al original) y las marca
 *   como pendientes de comprobación, sin declarar elegibilidad financiera automática.
 * - En cancelaciones reales sin folio/raw Syscom, separa costo estimado de catálogo de costo
 *   efectivamente incurrido (NULL = desconocido, pendiente de verificar posibles compras manuales).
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

    /**
     * Determina si una orden cancelada carece de evidencia local de adquisición automática.
     * No asume costo real cero ni pérdida confirmada: podría existir una compra manual pendiente de comprobar.
     */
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
     * Evalúa las relaciones aprobadas explícitas contra las órdenes cargadas en el periodo,
     * aplicando validaciones estrictas de aislamiento por cuenta, no ambigüedad y conservación de centavos.
     *
     * @param  Collection<int, MeliOrder>  $orders
     * @param  list<array<string, mixed>>|null  $approvedRelationsOverride
     * @param  callable(MeliOrder): ?int  $resolveHistoricalCostCents
     * @return array{
     *     linked_originals: array<string, array<string, mixed>>,
     *     linked_successors: array<string, array<string, mixed>>,
     *     rejected_relations: list<array<string, mixed>>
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

        // Indexar órdenes por (meli_account_id:order_id) para aislamiento estricto entre cuentas
        /** @var array<string, MeliOrder> $ordersByKey */
        $ordersByKey = [];
        foreach ($orders as $order) {
            $accId = (int) ($order->meli_account_id ?? 0);
            $oid = trim((string) ($order->order_id ?? ''));
            if ($accId > 0 && $oid !== '') {
                $ordersByKey[$accId.':'.$oid] = $order;
            }
        }

        $linkedOriginals = [];
        $linkedSuccessors = [];
        $rejected = [];
        $claimedSuccessors = [];
        $claimedOriginals = [];

        foreach ($relations as $rel) {
            if (! is_array($rel)) {
                continue;
            }

            $relAccountId = isset($rel['meli_account_id']) ? (int) $rel['meli_account_id'] : 0;
            $origOrderId = trim((string) ($rel['original_order_id'] ?? ''));
            $isApproved = (bool) ($rel['approved'] ?? false);
            $invoiceVerified = (bool) ($rel['invoice_verified'] ?? false);
            $invoiceRef = is_string($rel['invoice_reference'] ?? null) ? trim((string) $rel['invoice_reference']) : null;
            $rawSuccessors = is_array($rel['successors'] ?? null) ? $rel['successors'] : [];

            if (! $isApproved) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'relation_not_approved'];

                continue;
            }

            if ($relAccountId <= 0 || $origOrderId === '' || $rawSuccessors === []) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'incomplete_relation_definition'];

                continue;
            }

            $origKey = $relAccountId.':'.$origOrderId;
            if (isset($claimedOriginals[$origKey])) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_duplicate_original'];

                continue;
            }

            $origOrder = $ordersByKey[$origKey] ?? null;
            if ($origOrder === null) {
                // La orden original no está en el conjunto cargado (otra cuenta o fuera del periodo filtrado)
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'original_not_in_account_scope'];

                continue;
            }

            if (! $this->isPackSplittedOrder($origOrder)) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'original_not_pack_splitted'];

                continue;
            }

            $origUnits = max(0, (int) $origOrder->items->sum('quantity'));
            $validSuccessors = [];
            $successorUnitsSum = 0;
            $ambiguousReason = null;
            $seenInRelation = [];

            foreach ($rawSuccessors as $succDef) {
                if (! is_array($succDef)) {
                    $ambiguousReason = 'invalid_successor_entry';
                    break;
                }
                $succOrderId = trim((string) ($succDef['order_id'] ?? ''));
                $succUnits = (int) ($succDef['units'] ?? 0);
                if ($succOrderId === '' || $succOrderId === $origOrderId || $succUnits <= 0) {
                    $ambiguousReason = 'invalid_successor_units_or_id';
                    break;
                }

                $succKey = $relAccountId.':'.$succOrderId;
                if (isset($seenInRelation[$succKey]) || isset($claimedSuccessors[$succKey])) {
                    $ambiguousReason = 'ambiguous_duplicate_successor';
                    break;
                }

                $succOrder = $ordersByKey[$succKey] ?? null;
                if ($succOrder === null) {
                    $ambiguousReason = 'successor_missing_or_cross_account';
                    break;
                }

                if (in_array(strtolower(trim((string) $succOrder->status)), ['cancelled', 'canceled', 'invalid', 'expired'], true)) {
                    $ambiguousReason = 'successor_is_cancelled';
                    break;
                }

                $seenInRelation[$succKey] = true;
                $successorUnitsSum += $succUnits;
                $validSuccessors[] = [
                    'order_id' => $succOrderId,
                    'units' => $succUnits,
                    'order' => $succOrder,
                    'key' => $succKey,
                ];
            }

            if ($ambiguousReason !== null) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => $ambiguousReason];

                continue;
            }

            if ($origUnits > 0 && $successorUnitsSum !== $origUnits) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'ambiguous_units_mismatch'];

                continue;
            }

            $originalCostCents = $resolveHistoricalCostCents($origOrder);
            if ($originalCostCents === null || $originalCostCents <= 0) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'missing_original_historical_cost'];

                continue;
            }

            $allocInput = array_map(
                static fn (array $s): array => ['order_id' => $s['order_id'], 'units' => $s['units']],
                $validSuccessors
            );
            $allocatedMap = $this->allocateCostInCents($originalCostCents, $allocInput);
            if ($allocatedMap === [] || array_sum($allocatedMap) !== $originalCostCents) {
                $rejected[] = ['original_order_id' => $origOrderId, 'reason' => 'allocation_failed'];

                continue;
            }

            $origFolio = trim((string) ($origOrder->syscom_order_folio ?? ''));
            $claimedOriginals[$origKey] = true;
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

                $claimedSuccessors[$succKey] = true;
                $successorOrderIds[] = $succOrderId;

                $linkedSuccessors[$succKey] = [
                    'original_order_id' => $origOrderId,
                    'meli_account_id' => $relAccountId,
                    'allocated_units' => $s['units'],
                    'total_original_units' => $successorUnitsSum,
                    'original_cost_cents' => $originalCostCents,
                    'allocated_cost_cents' => $allocatedCents,
                    'local_registered_cost_cents' => $localRegisteredCents,
                    'cost_difference_cents' => $costDiffCents,
                    'original_syscom_folio' => $origFolio !== '' ? $origFolio : null,
                    'successor_syscom_folio' => $succFolio !== '' ? $succFolio : null,
                    'possible_duplicate_purchase' => $hasDistinctSuccessorFolio,
                    'invoice_verified' => $invoiceVerified,
                    'invoice_reference' => $invoiceRef !== '' ? $invoiceRef : null,
                ];
            }

            $linkedOriginals[$origKey] = [
                'original_order_id' => $origOrderId,
                'meli_account_id' => $relAccountId,
                'successor_order_ids' => $successorOrderIds,
                'original_cost_cents' => $originalCostCents,
                'invoice_verified' => $invoiceVerified,
                'invoice_reference' => $invoiceRef !== '' ? $invoiceRef : null,
            ];
        }

        return [
            'linked_originals' => $linkedOriginals,
            'linked_successors' => $linkedSuccessors,
            'rejected_relations' => $rejected,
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
