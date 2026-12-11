<?php

namespace App\Console\Commands;

use App\Models\FinancialSourceEvent;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MonthlyClose;
use App\Models\MonthlyCloseItem;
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
        {--account-id= : (Obligatorio) ID interno de cuenta ML}
        {--order-id= : (Obligatorio) order_id de ML existente perteneciente a la cuenta}
        {--limit=500 : Máximo de eventos históricos OTHER a revisar}
        {--dry-run : Simular sin realizar ninguna escritura en BD (siempre permitido)}';

    protected $description = 'Repara idempotentemente eventos fiscales históricos mal clasificados como OTHER para una cuenta y pedido específicos, bajo bandera PROFITABILITY_TAX_REPAIR_ENABLED y protección concurrente de periodos aprobados.';

    public function handle(
        MeliBillingNormalizer $normalizer,
        MeliOrderReconciliationCalculator $calculator,
    ): int {
        $dryRun = (bool) $this->option('dry-run');
        $rawAccountId = $this->option('account-id');
        $rawOrderId = $this->option('order-id');
        $limit = max(1, min(5000, (int) ($this->option('limit') ?: 500)));

        // 1. Bandera de seguridad: bloquear reparación efectiva por defecto (dry-run siempre permitido)
        if (! $dryRun && ! (bool) config('profitability.tax_repair_enabled', false)) {
            $this->error('Reparación fiscal deshabilitada por seguridad (PROFITABILITY_TAX_REPAIR_ENABLED=false). Use --dry-run para simular.');
            $this->line(json_encode([
                'status' => 'disabled_by_safety_flag',
                'dry_run' => false,
                'flag' => 'PROFITABILITY_TAX_REPAIR_ENABLED',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }

        // 2. Exigir --account-id y --order-id obligatorios y existentes (sin ampliar jamás el alcance)
        $trimmedAcc = trim((string) ($rawAccountId ?? ''));
        if ($trimmedAcc === '' || ! ctype_digit($trimmedAcc) || (int) $trimmedAcc <= 0) {
            $this->error('El parámetro --account-id es obligatorio y debe ser un entero positivo.');

            return self::FAILURE;
        }
        $accountId = (int) $trimmedAcc;
        if (! MeliAccount::query()->whereKey($accountId)->exists()) {
            $this->error("Cuenta ML interna #{$accountId} no encontrada. Abortando.");

            return self::FAILURE;
        }

        $trimmedOrder = trim((string) ($rawOrderId ?? ''));
        if ($trimmedOrder === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $trimmedOrder) !== 1) {
            $this->error('El parámetro --order-id es obligatorio y debe tener formato válido.');

            return self::FAILURE;
        }
        $orderId = $trimmedOrder;

        $orderModel = MeliOrder::query()
            ->where('meli_account_id', $accountId)
            ->where('order_id', $orderId)
            ->first();

        if ($orderModel === null) {
            $this->error("Pedido {$orderId} inexistente para la cuenta ML interna #{$accountId}. Abortando.");

            return self::FAILURE;
        }

        // 3. Exclusión compartida con MeliFinancialEventSyncService (jamás en --dry-run para garantizar 0 escrituras BD)
        $lock = null;
        if (! $dryRun) {
            $lockKey = "profitability:sync-financial-events:account:{$accountId}";
            $lock = Cache::lock($lockKey, 300);

            if (! $lock->get()) {
                $this->warn('Ya existe una sincronización o reparación financiera en ejecución para esta cuenta.');
                $this->line(json_encode([
                    'status' => 'locked',
                    'dry_run' => false,
                    'lock_key' => $lockKey,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::FAILURE;
            }
        }

        try {
            $candidates = FinancialSourceEvent::query()
                ->where('meli_account_id', $accountId)
                ->where(function ($q) use ($orderModel, $orderId): void {
                    $q->where('meli_order_id', $orderModel->id)
                        ->orWhere('order_id', $orderId);
                })
                ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                ->whereIn('movement_type', ['TAX_WITHHOLDING', 'TAX_REFUND'])
                ->where('event_category', 'unclassified')
                ->where('reconciliation_status', 'unclassified')
                ->orderBy('id')
                ->limit($limit)
                ->get();

            $now = Carbon::now();

            $stats = [
                'status' => 'completed',
                'dry_run' => $dryRun,
                'account_id' => $accountId,
                'order_id' => $orderId,
                'scanned' => $candidates->count(),
                'reclassified' => 0,
                'superseded_duplicates' => 0,
                'unresolvable_needs_resync' => 0,
                'skipped_approved_period' => 0,
                'orders_recalculated' => 0,
            ];

            if ($candidates->isEmpty()) {
                $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }

            $processOrder = function () use (
                $candidates,
                $orderModel,
                $accountId,
                $normalizer,
                $calculator,
                $dryRun,
                $now,
                &$stats,
            ): void {
                // Bloquear orden y verificar periodos aprobados/liquidados DENTRO de la transacción (protección concurrente)
                $lockedOrder = $dryRun
                    ? $orderModel
                    : MeliOrder::query()->whereKey($orderModel->id)->lockForUpdate()->first();

                if ($lockedOrder === null) {
                    return;
                }

                $affectedPeriods = $this->collectAffectedPeriods($candidates->all(), $lockedOrder);
                if ($this->hasApprovedOrSettledCloseLocked($accountId, $lockedOrder->id, $affectedPeriods, ! $dryRun)) {
                    $stats['skipped_approved_period'] += $candidates->count();

                    return;
                }

                $orderModified = false;

                foreach ($candidates as $event) {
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

                    // Camino A: Evidencia fiscal real inequívoca (IVA o ISR) -> identidad canónica unificada con MeliBillingNormalizer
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

                        if ($locked->movement_type === 'TAX_REFUND') {
                            $targetRefundedCents = $this->resolveCumulativeRefundedCents($locked, $payload);
                            $canonicalExternalId = "{$baseIdentity}:refund:cum:{$targetRefundedCents}";
                        } else {
                            $canonicalExternalId = "{$baseIdentity}:orig";
                        }

                        $canonicalIdempotencyKey = hash('sha256', implode('|', [
                            FinancialSourceEvent::SOURCE_ML_BILLING,
                            (string) $locked->meli_account_id,
                            (string) $locked->order_id,
                            $canonicalExternalId,
                        ]));

                        // Verificar duplicado por idempotency_key canónica o identidad fiscal inequívoca (tax_id / categoría + entidad)
                        $existingCanonical = FinancialSourceEvent::query()
                            ->where('id', '!=', $locked->id)
                            ->where('meli_account_id', $locked->meli_account_id)
                            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                            ->where('reconciliation_status', '!=', 'superseded_by_repair')
                            ->where(function ($q) use ($canonicalIdempotencyKey, $canonicalExternalId): void {
                                $q->where('idempotency_key', $canonicalIdempotencyKey)
                                    ->orWhere('external_event_id', $canonicalExternalId);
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
                                        'canonical_external_event_id' => $canonicalExternalId,
                                        'canonical_idempotency_key' => $canonicalIdempotencyKey,
                                    ]),
                                ])->save();
                            }

                            continue;
                        }

                        // Reclasificar preservando identidad canónica exacta (unificada con MeliBillingNormalizer)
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

                    // Camino B: Sin concepto IVA/ISR en evidencia -> SOLO se admite sustitución si existe
                    // tax_id explícito con coincidencia inequívoca. JAMÁS sustituir por coincidencia monetaria.
                    if ($taxId !== '') {
                        $taxIdMatches = FinancialSourceEvent::query()
                            ->where('id', '!=', $locked->id)
                            ->where('meli_account_id', $locked->meli_account_id)
                            ->where('order_id', $locked->order_id)
                            ->where('payment_id', $locked->payment_id)
                            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
                            ->where('movement_type', $locked->movement_type)
                            ->whereIn('event_category', ['tax_iva', 'tax_isr'])
                            ->where('reconciliation_status', '!=', 'superseded_by_repair')
                            ->where('external_event_id', 'like', "%:id:{$taxId}:%")
                            ->get();

                        if ($taxIdMatches->count() === 1) {
                            $match = $taxIdMatches->first();
                            $stats['superseded_duplicates']++;
                            $orderModified = true;

                            if (! $dryRun) {
                                $locked->forceFill([
                                    'reconciliation_status' => 'superseded_by_repair',
                                    'payload' => array_merge($payload, [
                                        'repaired_at' => $now->toIso8601String(),
                                        'repair_action' => 'superseded_by_tax_id_match',
                                        'superseded_by_event_id' => $match->id,
                                        'superseded_by_category' => $match->event_category,
                                    ]),
                                ])->save();
                            }

                            continue;
                        }
                    }

                    $stats['unresolvable_needs_resync']++;
                }

                if (! $dryRun && $orderModified) {
                    $calculator->recalculateForOrder($lockedOrder, false, $now);
                    $stats['orders_recalculated']++;
                }
            };

            if ($dryRun) {
                $processOrder();
            } else {
                DB::transaction($processOrder);
            }

            $this->line(json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Resuelve el importe acumulado de devolución en centavos igual que MeliBillingNormalizer (`:refund:cum:{cents}`).
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveCumulativeRefundedCents(FinancialSourceEvent $event, array $payload): int
    {
        if (isset($payload['cumulative_refunded_cents']) && is_numeric($payload['cumulative_refunded_cents']) && (int) $payload['cumulative_refunded_cents'] > 0) {
            return abs((int) $payload['cumulative_refunded_cents']);
        }

        if (is_numeric($event->raw_amount_cents) && abs((int) $event->raw_amount_cents) > 0) {
            return abs((int) $event->raw_amount_cents);
        }

        return abs((int) $event->amount_cents);
    }

    /**
     * @param  list<FinancialSourceEvent>  $events
     * @return list<string>
     */
    private function collectAffectedPeriods(array $events, MeliOrder $order): array
    {
        $periods = [];
        foreach ($events as $e) {
            if (filled($e->accounting_period)) {
                $periods[] = trim((string) $e->accounting_period);
            } elseif ($e->event_date !== null) {
                $periods[] = $e->event_date->format('Y-m');
            }
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $dateCandidate = $raw['date_created'] ?? $order->created_at?->toIso8601String();
        if (is_scalar($dateCandidate) && trim((string) $dateCandidate) !== '') {
            try {
                $periods[] = Carbon::parse((string) $dateCandidate)->format('Y-m');
            } catch (\Throwable) {
                // noop
            }
        }

        return array_values(array_unique(array_filter($periods, static fn (string $p): bool => $p !== '')));
    }

    /**
     * Verifica bajo bloqueo de fila (cuando no es dry-run) si existe un cierre mensual aprobado o liquidado
     * que cubra los periodos afectados o incluya explícitamente este pedido (protección contra aprobaciones concurrentes).
     *
     * @param  list<string>  $periods
     */
    private function hasApprovedOrSettledCloseLocked(
        int $accountId,
        int $meliOrderId,
        array $periods,
        bool $useLock,
    ): bool {
        if (! Schema::hasTable('monthly_closes')) {
            return false;
        }

        if ($periods !== []) {
            $closeQuery = MonthlyClose::query()
                ->whereIn('period_ym', $periods)
                ->whereIn('status', [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO])
                ->where(function ($q) use ($accountId): void {
                    $q->where('meli_account_id', $accountId)
                        ->orWhereNull('meli_account_id');
                });

            if ($useLock) {
                $closeQuery->lockForUpdate();
            }

            if ($closeQuery->exists()) {
                return true;
            }
        }

        if (Schema::hasTable('monthly_close_items')) {
            $itemQuery = MonthlyCloseItem::query()
                ->where('meli_order_id', $meliOrderId)
                ->whereHas('monthlyClose', function ($q): void {
                    $q->whereIn('status', [MonthlyClose::STATUS_APROBADO, MonthlyClose::STATUS_LIQUIDADO]);
                });

            if ($useLock) {
                $itemQuery->lockForUpdate();
            }

            if ($itemQuery->exists()) {
                return true;
            }
        }

        return false;
    }
}
