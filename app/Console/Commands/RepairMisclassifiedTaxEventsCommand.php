<?php

namespace App\Console\Commands;

use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MonthlyClose;
use App\Services\Profitability\MeliBillingNormalizer;
use App\Services\Profitability\MeliOrderReconciliationCalculator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RepairMisclassifiedTaxEventsCommand extends Command
{
    protected $signature = 'profitability:repair-misclassified-taxes
        {--account-id= : Limitar reparación a una cuenta ML interna específica}
        {--order-id= : Limitar reparación a un order_id de ML específico}
        {--limit=500 : Máximo de eventos históricos OTHER a revisar}
        {--dry-run : Simular sin realizar ninguna escritura en BD}';

    protected $description = 'Repara idempotentemente eventos fiscales históricos mal clasificados como OTHER con identidad canónica, transacción por pedido, exclusión compartida y protección de periodos aprobados.';

    public function handle(
        MeliBillingNormalizer $normalizer,
        MeliOrderReconciliationCalculator $calculator,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $rawAccountId = $this->option('account-id');
        $rawOrderId = $this->option('order-id');
        $limit = max(1, min(5000, (int) ($this->option('limit') ?: 500)));

        // 1. Validación estricta de alcance: rechazar cuenta o pedido inválido sin ampliar jamás el alcance.
        $accountId = null;
        if ($rawAccountId !== null) {
            $trimmedAcc = trim((string) $rawAccountId);
            if ($trimmedAcc === '' || ! ctype_digit($trimmedAcc) || (int) $trimmedAcc <= 0) {
                $this->error("Parámetro --account-id inválido: '{$rawAccountId}'. Abortando sin ampliar alcance.");

                return self::FAILURE;
            }
            $accountId = (int) $trimmedAcc;
            if (! MeliAccount::query()->whereKey($accountId)->exists()) {
                $this->error("Cuenta ML interna #{$accountId} no encontrada. Abortando sin ampliar alcance.");

                return self::FAILURE;
            }
        }

        $orderId = null;
        if ($rawOrderId !== null) {
            $trimmedOrder = trim((string) $rawOrderId);
            if ($trimmedOrder === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $trimmedOrder) !== 1) {
                $this->error("Parámetro --order-id inválido: '{$rawOrderId}'. Abortando sin ampliar alcance.");

                return self::FAILURE;
            }
            $orderId = $trimmedOrder;

            if ($accountId !== null) {
                $orderCheck = MeliOrder::query()->where('order_id', $orderId)->first(['id', 'meli_account_id']);
                if ($orderCheck !== null && (int) $orderCheck->meli_account_id !== $accountId) {
                    $this->error("La orden {$orderId} no pertenece a la cuenta ML interna #{$accountId}. Abortando.");

                    return self::FAILURE;
                }
            }
        }

        // 2. Exclusión compartida con MeliFinancialEventSyncService (jamás en --dry-run para garantizar 0 escrituras BD)
        $lock = null;
        if (! $dryRun) {
            $lockKey = 'profitability:sync-financial-events:'.($accountId !== null ? "account:{$accountId}" : 'all');
            $lock = Cache::lock($lockKey, 300);

            if (! $lock->get()) {
                $this->warn('Ya existe una sincronización o reparación financiera en ejecución para este alcance.');
                $this->line(json_encode([
                    'status' => 'locked',
                    'dry_run' => false,
                    'lock_key' => $lockKey,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::FAILURE;
            }
        }

        try {
            $query = FinancialSourceEvent::query()
                ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                ->whereIn('movement_type', ['TAX_WITHHOLDING', 'TAX_REFUND'])
                ->where('event_category', 'unclassified')
                ->where('reconciliation_status', 'unclassified')
                ->orderBy('id')
                ->limit($limit);

            if ($accountId !== null) {
                $query->where('meli_account_id', $accountId);
            }
            if ($orderId !== null) {
                $query->where('order_id', $orderId);
            }

            $candidates = $query->get();
            $now = Carbon::now();

            $stats = [
                'status' => 'completed',
                'dry_run' => $dryRun,
                'scanned' => $candidates->count(),
                'reclassified' => 0,
                'superseded_duplicates' => 0,
                'unresolvable_needs_resync' => 0,
                'skipped_approved_period' => 0,
                'skipped_locked_account' => 0,
                'orders_recalculated' => 0,
            ];

            // Agrupar por pedido para reparar y recalcular atómicamente dentro de una transacción por pedido.
            $groupedByOrder = $candidates->groupBy(static fn (FinancialSourceEvent $e): string => $e->meli_order_id !== null
                ? 'id:'.$e->meli_order_id
                : 'ext:'.$e->meli_account_id.':'.$e->order_id);

            foreach ($groupedByOrder as $orderEvents) {
                /** @var FinancialSourceEvent $firstEvent */
                $firstEvent = $orderEvents->first();
                $orderAccountId = (int) $firstEvent->meli_account_id;

                $orderModel = $firstEvent->meli_order_id !== null
                    ? MeliOrder::query()->find($firstEvent->meli_order_id)
                    : MeliOrder::query()
                        ->where('meli_account_id', $orderAccountId)
                        ->where('order_id', $firstEvent->order_id)
                        ->first();

                // 3. Protección de periodos aprobados/liquidados (MonthlyClose)
                $affectedPeriods = $this->collectAffectedPeriods($orderEvents->all(), $orderModel);
                if ($this->hasApprovedOrSettledClose($orderAccountId, $affectedPeriods)) {
                    $stats['skipped_approved_period'] += $orderEvents->count();

                    continue;
                }

                // Si se ejecuta sin --account-id, adquirir también exclusión por cuenta específica del pedido
                $perAccountLock = null;
                if (! $dryRun && $accountId === null) {
                    $perAccountLock = Cache::lock("profitability:sync-financial-events:account:{$orderAccountId}", 300);
                    if (! $perAccountLock->get()) {
                        $stats['skipped_locked_account'] += $orderEvents->count();

                        continue;
                    }
                }

                try {
                    $processOrder = function () use (
                        $orderEvents,
                        $orderModel,
                        $normalizer,
                        $calculator,
                        $dryRun,
                        $now,
                        &$stats,
                    ): void {
                        $orderModified = false;

                        foreach ($orderEvents as $event) {
                            $locked = $dryRun
                                ? $event
                                : FinancialSourceEvent::query()->whereKey($event->id)->lockForUpdate()->first();

                            if ($locked === null
                                || $locked->event_category !== 'unclassified'
                                || $locked->reconciliation_status !== 'unclassified') {
                                continue;
                            }

                            $payload = is_array($locked->payload) ? $locked->payload : [];
                            $evidence = is_array($payload['raw_tax_evidence'] ?? null) ? $payload['raw_tax_evidence'] : $payload;

                            $detectedConcept = $normalizer->normalizeTaxConcept($evidence);
                            $detectedEntity = $normalizer->normalizeTaxEntity($evidence);
                            $taxId = trim((string) ($evidence['tax_id'] ?? $payload['tax_id'] ?? $evidence['id'] ?? ''));

                            // Camino A: Evidencia fiscal real permite identificar IVA o ISR con identidad canónica
                            if (in_array($detectedConcept, ['iva', 'isr'], true)) {
                                $newCategory = $detectedConcept === 'iva' ? 'tax_iva' : 'tax_isr';
                                $baseIdentity = $normalizer->taxBaseIdentity(
                                    accountId: (int) $locked->meli_account_id,
                                    orderId: (string) $locked->order_id,
                                    paymentId: trim((string) ($locked->payment_id ?? 'unknown_payment')),
                                    concept: $detectedConcept,
                                    entity: $detectedEntity,
                                    taxId: $taxId !== '' ? $taxId : null,
                                );

                                $canonicalExternalId = $locked->movement_type === 'TAX_REFUND'
                                    ? $baseIdentity.':refund:r'.max(1, (int) $locked->revision_number)
                                    : $baseIdentity.':orig';

                                $canonicalIdempotencyKey = hash('sha256', implode('|', [
                                    FinancialSourceEvent::SOURCE_ML_BILLING,
                                    (string) $locked->meli_account_id,
                                    (string) $locked->order_id,
                                    $canonicalExternalId,
                                ]));

                                // Verificar si ya existe un evento canónico limpio (por idempotency_key o identidad fiscal exacta, NUNCA solo por importe)
                                $existingCanonical = FinancialSourceEvent::query()
                                    ->where('id', '!=', $locked->id)
                                    ->where('meli_account_id', $locked->meli_account_id)
                                    ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                                    ->where('reconciliation_status', '!=', 'superseded_by_repair')
                                    ->where(function ($q) use ($canonicalIdempotencyKey, $locked, $newCategory): void {
                                        $q->where('idempotency_key', $canonicalIdempotencyKey)
                                            ->orWhere(function ($q2) use ($locked, $newCategory): void {
                                                $q2->where('order_id', $locked->order_id)
                                                    ->where('payment_id', $locked->payment_id)
                                                    ->where('movement_type', $locked->movement_type)
                                                    ->where('event_category', $newCategory)
                                                    ->where('amount_cents', $locked->amount_cents);
                                            });
                                    })
                                    ->first();

                                if ($existingCanonical !== null) {
                                    $stats['superseded_duplicates']++;
                                    $orderModified = true;

                                    if (! $dryRun) {
                                        $locked->forceFill([
                                            'reconciliation_status' => 'superseded_by_repair',
                                            'payload' => array_merge($payload, [
                                                'repaired_at' => $now->toIso8601String(),
                                                'repair_action' => 'superseded_by_canonical_tax_event',
                                                'superseded_by_event_id' => $existingCanonical->id,
                                                'superseded_by_category' => $existingCanonical->event_category,
                                                'canonical_idempotency_key' => $canonicalIdempotencyKey,
                                            ]),
                                        ])->save();
                                    }

                                    continue;
                                }

                                // Reclasificar preservando identidad canónica e idempotencia ante resincronización posterior
                                $stats['reclassified']++;
                                $orderModified = true;

                                if (! $dryRun) {
                                    $locked->forceFill([
                                        'event_category' => $newCategory,
                                        'movement_subtype' => strtoupper($detectedConcept),
                                        'reconciliation_status' => 'reconciled',
                                        'external_event_id' => $canonicalExternalId,
                                        'idempotency_key' => $canonicalIdempotencyKey,
                                        'payload' => array_merge($payload, [
                                            'tax_base_identity' => $baseIdentity,
                                            'concept' => $detectedConcept,
                                            'entity' => $detectedEntity !== '' ? $detectedEntity : null,
                                            'legacy_external_event_id' => $locked->external_event_id,
                                            'legacy_idempotency_key' => $locked->idempotency_key,
                                            'repaired_from_other' => true,
                                            'repaired_at' => $now->toIso8601String(),
                                            'repair_action' => 'reclassified_with_canonical_identity',
                                        ]),
                                    ])->save();
                                }

                                continue;
                            }

                            // Camino B: Sin concepto IVA/ISR en evidencia — JAMÁS sustituir exclusivamente por importe.
                            // Solo se admite sustitución si existe match inequívoco por tax_id o si es un evento legado
                            // ':other:' con una correspondencia única no ambigua contra un evento limpio ya resincronizado.
                            $safeMatch = $this->findNonAmbiguousCleanMatch($locked, $taxId);
                            if ($safeMatch !== null) {
                                $stats['superseded_duplicates']++;
                                $orderModified = true;

                                if (! $dryRun) {
                                    $locked->forceFill([
                                        'reconciliation_status' => 'superseded_by_repair',
                                        'payload' => array_merge($payload, [
                                            'repaired_at' => $now->toIso8601String(),
                                            'repair_action' => 'superseded_by_verified_clean_event',
                                            'superseded_by_event_id' => $safeMatch->id,
                                            'superseded_by_category' => $safeMatch->event_category,
                                        ]),
                                    ])->save();
                                }

                                continue;
                            }

                            $stats['unresolvable_needs_resync']++;
                        }

                        if (! $dryRun && $orderModified && $orderModel !== null) {
                            $calculator->recalculateForOrder($orderModel, false, $now);
                            $stats['orders_recalculated']++;
                        }
                    };

                    if ($dryRun) {
                        $processOrder();
                    } else {
                        DB::transaction($processOrder);
                    }
                } finally {
                    $perAccountLock?->release();
                }
            }

            $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Busca un evento limpio ya resincronizado que reemplace sin ambigüedad a un evento legado sin evidencia.
     * Rechaza coincidencias exclusivamente por importe cuando existan múltiples candidatos o eventos sin patrón legado.
     */
    private function findNonAmbiguousCleanMatch(FinancialSourceEvent $legacyEvent, string $taxId): ?FinancialSourceEvent
    {
        $baseQuery = FinancialSourceEvent::query()
            ->where('id', '!=', $legacyEvent->id)
            ->where('meli_account_id', $legacyEvent->meli_account_id)
            ->where('order_id', $legacyEvent->order_id)
            ->where('payment_id', $legacyEvent->payment_id)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->where('movement_type', $legacyEvent->movement_type)
            ->whereIn('event_category', ['tax_iva', 'tax_isr'])
            ->where('reconciliation_status', '!=', 'superseded_by_repair');

        // 1. Si hay tax_id explícito, exigir coincidencia exacta por tax_id (nunca por importe solo)
        if ($taxId !== '') {
            $byTaxId = (clone $baseQuery)
                ->where('external_event_id', 'like', "%:id:{$taxId}:%")
                ->get();

            return $byTaxId->count() === 1 ? $byTaxId->first() : null;
        }

        // 2. Si NO hay tax_id ni concepto en evidencia, exigir:
        //    - patrón legado explícito `:other:` en external_event_id
        //    - exactamente 1 evento limpio con ese (pago, tipo, importe)
        //    - exactamente 1 evento unclassified en ese (pago, tipo, importe) para evitar colisión IVA/ISR del mismo monto
        if (! str_contains((string) $legacyEvent->external_event_id, ':other:')) {
            return null;
        }

        $cleanMatches = (clone $baseQuery)
            ->where('amount_cents', $legacyEvent->amount_cents)
            ->get();

        if ($cleanMatches->count() !== 1) {
            return null;
        }

        $siblingUnclassifiedCount = FinancialSourceEvent::query()
            ->where('meli_account_id', $legacyEvent->meli_account_id)
            ->where('order_id', $legacyEvent->order_id)
            ->where('payment_id', $legacyEvent->payment_id)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->where('movement_type', $legacyEvent->movement_type)
            ->where('event_category', 'unclassified')
            ->where('reconciliation_status', 'unclassified')
            ->where('amount_cents', $legacyEvent->amount_cents)
            ->count();

        if ($siblingUnclassifiedCount !== 1) {
            return null;
        }

        return $cleanMatches->first();
    }

    /**
     * @param  list<FinancialSourceEvent>  $events
     * @return list<string>
     */
    private function collectAffectedPeriods(array $events, ?MeliOrder $order): array
    {
        $periods = [];
        foreach ($events as $e) {
            if (filled($e->accounting_period)) {
                $periods[] = trim((string) $e->accounting_period);
            } elseif ($e->event_date !== null) {
                $periods[] = $e->event_date->format('Y-m');
            }
        }

        if ($order !== null) {
            $raw = is_array($order->raw) ? $order->raw : [];
            $dateCandidate = $raw['date_created'] ?? $order->created_at?->toIso8601String();
            if (is_scalar($dateCandidate) && trim((string) $dateCandidate) !== '') {
                try {
                    $periods[] = Carbon::parse((string) $dateCandidate)->format('Y-m');
                } catch (\Throwable) {
                    // noop
                }
            }
        }

        return array_values(array_unique(array_filter($periods, static fn (string $p): bool => $p !== '')));
    }

    /**
     * @param  list<string>  $periods
     */
    private function hasApprovedOrSettledClose(int $accountId, array $periods): bool
    {
        if ($periods === [] || ! Schema::hasTable('monthly_closes')) {
            return false;
        }

        return MonthlyClose::query()
            ->whereIn('period_ym', $periods)
            ->whereIn('status', [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO])
            ->where(function ($q) use ($accountId): void {
                $q->where('meli_account_id', $accountId)
                    ->orWhereNull('meli_account_id');
            })
            ->exists();
    }
}
