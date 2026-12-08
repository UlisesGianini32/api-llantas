<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use App\Services\MercadoLibre\PendingShipmentsRotationStore;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * R4.4.1 — Reconciliación automática de envíos pendientes (pending/buffered y predespacho).
 *
 * - Selección acotada por paginación keyset (`MIN(id) > cursor`) reutilizando
 *   `meli_orders_account_status_index(meli_account_id, status)` sin cargar todo el universo en RAM.
 * - Rotación justa multicuenta con cuota reservada para reintentos con backoff vencido (`retryDue`).
 * - Presupuesto estricto propagado hasta HTTP/OAuth y límite global de duración (< lock TTL).
 * - Aislamiento de excepciones inesperadas por envío y por cuenta.
 */
class AmsRefreshPendingShipmentsCommand extends Command
{
    public const RUN_LOCK_KEY = 'ams:refresh-pending-shipments:run';

    /** @var list<string> */
    private const TERMINAL_STATUSES = [
        'shipped',
        'delivered',
        'cancelled',
        'not_delivered',
        'in_transit',
    ];

    /** @var list<string> */
    private const TERMINAL_SUBSTATUSES = [
        'cancelled',
        'delivered',
        'shipped',
        'picked_up',
        'dropped_off',
        'in_transit',
        'not_delivered',
        'returned',
        'out_for_delivery',
        'in_hub',
        'at_destination',
    ];

    /** @var list<string> */
    private const READY_TO_SHIP_PRE_LABEL_SUBSTATUSES = [
        'buffered',
        'invoice_pending',
        'waiting_for_carrier_authorization',
        'waiting_for_label',
        'creating_route',
        'handling',
        'pending',
        'manufacturing',
        'cost_exceeded',
        'under_review',
    ];

    protected $signature = 'ams:refresh-pending-shipments
                            {--account_id= : ID de una cuenta ML específica (opcional)}
                            {--max= : Tope global de shipping_ids a consultar (default config scheduler.pending_shipments_max)}
                            {--max-http= : Presupuesto máximo de solicitudes HTTP incluyendo reintentos y OAuth}
                            {--max-seconds= : Límite máximo de duración en segundos}';

    protected $description = 'Reconcilia envíos pendientes (pending/buffered y predespacho) contra Mercado Libre con rotación justa multicuenta y paginación acotada.';

    public function handle(
        MeliOrderSyncService $sync,
        PendingShipmentsRotationStore $rotationStore,
        MeliOrderSyncHealthStore $healthStore
    ): int {
        $lock = Cache::lock(self::RUN_LOCK_KEY, 180);
        if (! $lock->get()) {
            $this->warn('Ya existe una ejecución activa de ams:refresh-pending-shipments; se omite.');
            Log::channel('meli_orders')->info('ams:refresh-pending-shipments omitido por lock activo');

            return self::SUCCESS;
        }

        $runId = (string) Str::uuid();
        $startedAt = microtime(true);

        try {
            $rawAccountId = $this->option('account_id');
            $rawMax = $this->option('max');
            $rawMaxHttp = $this->option('max-http');
            $rawMaxSeconds = $this->option('max-seconds');

            $maxShipments = ($rawMax !== null && trim((string) $rawMax) !== '')
                ? max(1, min(150, (int) $rawMax))
                : max(1, (int) config('scheduler.pending_shipments_max', 30));

            $maxHttp = ($rawMaxHttp !== null && trim((string) $rawMaxHttp) !== '')
                ? max(1, min(300, (int) $rawMaxHttp))
                : max(1, (int) config('scheduler.pending_shipments_max_http_requests', 60));

            $maxSeconds = ($rawMaxSeconds !== null && trim((string) $rawMaxSeconds) !== '')
                ? max(5, min(150, (int) $rawMaxSeconds))
                : max(15, min(150, (int) config('scheduler.pending_shipments_max_seconds', 90)));

            $deadline = $startedAt + $maxSeconds;

            $accounts = MeliAccount::query()
                ->with('user')
                ->when($rawAccountId !== null && trim((string) $rawAccountId) !== '', fn ($q) => $q->whereKey((int) $rawAccountId))
                ->orderBy('id')
                ->get()
                ->filter(fn (MeliAccount $acc): bool => $acc->user !== null)
                ->keyBy('id');

            if ($accounts->isEmpty()) {
                $this->warn('No se encontraron cuentas Mercado Libre activas.');

                return self::SUCCESS;
            }

            $rotationState = $rotationStore->all();
            $accountCursors = $rotationStore->getAccountCursors();
            $scanLimitPerAccount = max(60, min(200, $maxShipments * 3));
            $retryQuotaPerAccount = max(1, min(3, intdiv($maxShipments, 5)));

            $prioritizedByAccount = [];
            $candidateMinOrderIdMap = [];
            $windowReachedEndByAccount = [];
            $windowCountByAccount = [];

            foreach ($accounts as $accountId => $account) {
                $cursorId = (int) ($accountCursors[(int) $accountId] ?? 0);
                $window = $this->fetchBoundedCandidatesForAccount(
                    (int) $accountId,
                    $cursorId,
                    $scanLimitPerAccount,
                    $rotationStore->dueRetryShippingIdsForAccount((int) $accountId, $rotationState)
                );

                $candidates = $window['candidates'];
                $windowReachedEndByAccount[(int) $accountId] = $window['reached_end'];
                $windowCountByAccount[(int) $accountId] = count($candidates);

                foreach ($candidates as $c) {
                    $candidateMinOrderIdMap[(int) $accountId][$c['shipping_id']] = $c['min_order_id'];
                }

                if ($candidates === []) {
                    $accountCursors[(int) $accountId] = 0;

                    continue;
                }

                $ordered = $rotationStore->prioritizeAccountCandidates(
                    accountId: (int) $accountId,
                    candidates: $candidates,
                    state: $rotationState,
                    retryQuota: $retryQuotaPerAccount,
                );

                if ($ordered !== []) {
                    $prioritizedByAccount[(int) $accountId] = $ordered;
                }
            }

            $totalScannedCandidates = array_sum($windowCountByAccount);

            if ($prioritizedByAccount === []) {
                $rotationStore->saveAccountCursors($accountCursors);
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $healthStore->recordPendingShipmentsRun([
                    'status' => MeliOrderSyncHealthStore::STATUS_SUCCESS,
                    'candidates' => $totalScannedCandidates,
                    'consulted' => 0,
                    'updated' => 0,
                    'transitioned_to_ready_to_print' => 0,
                    'errors' => 0,
                    'http_requests' => 0,
                    'budget_exhausted' => false,
                    'remaining_pending' => $totalScannedCandidates,
                    'duration_ms' => $durationMs,
                ]);
                $this->info('No hay envíos pendientes elegibles por reconciliar en este ciclo.');

                return self::SUCCESS;
            }

            $selectedByAccount = $this->selectRoundRobinBatch($prioritizedByAccount, $maxShipments);
            $totalSelected = array_sum(array_map('count', $selectedByAccount));

            $delayUs = max(0, (int) config('ams_colecta.refresh_shipments_delay_micros', 80000));
            $totalConsulted = 0;
            $totalUpdated = 0;
            $totalTransitioned = 0;
            $totalErrors = 0;
            $totalHttpUsed = 0;
            $rateLimitedAny = false;
            $budgetExhausted = false;

            foreach ($selectedByAccount as $accountId => $shippingIds) {
                if ($totalHttpUsed >= $maxHttp || microtime(true) >= $deadline) {
                    $budgetExhausted = true;
                    break;
                }

                try {
                    /** @var MeliAccount|null $account */
                    $account = $accounts->get($accountId);
                    if (! $account || (! filled($account->access_token) && ! filled($account->refresh_token))) {
                        $totalErrors++;
                        Log::channel('meli_orders')->warning('ams:refresh-pending-shipments cuenta sin credenciales', [
                            'run_id' => $runId,
                            'meli_account_id' => $accountId,
                        ]);

                        continue;
                    }

                    $apiUser = $sync->makeApiUserForAccount($account);
                    if (! $apiUser) {
                        $totalErrors++;

                        continue;
                    }

                    $accConsulted = 0;
                    $accUpdated = 0;
                    $accTransitioned = 0;
                    $accErrors = 0;
                    $accHttp = 0;
                    $accRateLimited = false;
                    $maxProcessedMinOrderId = (int) ($accountCursors[$accountId] ?? 0);

                    foreach ($shippingIds as $shippingId) {
                        $remainingHttp = $maxHttp - $totalHttpUsed;
                        if ($remainingHttp <= 0 || microtime(true) >= $deadline) {
                            $budgetExhausted = true;
                            break;
                        }

                        try {
                            $report = $sync->refreshSingleShipmentWithReport(
                                user: $apiUser,
                                shippingId: $shippingId,
                                expectedMeliAccountId: (int) $account->id,
                                maxAttempts: 2,
                                remainingHttpBudget: $remainingHttp,
                                deadlineMonotonic: $deadline,
                            );
                        } catch (\Throwable $shipmentException) {
                            $rotationStore->recordFailure($rotationState, (int) $account->id, $shippingId);
                            $accConsulted++;
                            $totalConsulted++;
                            $accErrors++;
                            $totalErrors++;
                            Log::channel('meli_orders')->error('ams:refresh-pending-shipments excepción inesperada en envío', [
                                'run_id' => $runId,
                                'meli_account_id' => $account->id,
                                'shipping_id' => $shippingId,
                                'error' => $healthStore->sanitize($shipmentException->getMessage()),
                            ]);

                            continue;
                        }

                        $accConsulted++;
                        $totalConsulted++;
                        $accHttp += $report['http_requests'];
                        $totalHttpUsed += $report['http_requests'];

                        $minId = (int) ($candidateMinOrderIdMap[$accountId][$shippingId] ?? 0);
                        if ($minId > $maxProcessedMinOrderId) {
                            $maxProcessedMinOrderId = $minId;
                        }

                        if (! empty($report['budget_exhausted'])) {
                            $budgetExhausted = true;
                        }

                        if ($report['ok']) {
                            $rotationStore->recordSuccess($rotationState, (int) $account->id, $shippingId);
                            if ($report['touched_rows'] > 0) {
                                $accUpdated += $report['touched_rows'];
                                $totalUpdated += $report['touched_rows'];
                            }
                            if ($report['transitioned_to_ready_to_print']) {
                                $accTransitioned++;
                                $totalTransitioned++;
                            }
                        } else {
                            // No marcar como exitoso; registrar fallo/backoff salvo que solo se haya agotado el presupuesto sin intentar.
                            if ($report['http_requests'] > 0 || empty($report['budget_exhausted'])) {
                                $rotationStore->recordFailure($rotationState, (int) $account->id, $shippingId);
                                $accErrors++;
                                $totalErrors++;
                            }

                            if ($report['rate_limited']) {
                                $accRateLimited = true;
                                $rateLimitedAny = true;
                                Log::channel('meli_orders')->warning('ams:refresh-pending-shipments interrumpido por 429 persistente', [
                                    'run_id' => $runId,
                                    'meli_account_id' => $account->id,
                                    'shipping_id' => $shippingId,
                                    'http_requests' => $accHttp,
                                ]);
                                break;
                            }
                        }

                        if ($budgetExhausted) {
                            break;
                        }

                        if ($delayUs > 0 && (microtime(true) + ($delayUs / 1_000_000)) < $deadline) {
                            usleep($delayUs);
                        }
                    }

                    // Actualizar cursor keyset de la cuenta (envuelve a 0 al llegar al final de la ventana).
                    $accountCursors[$accountId] = (! empty($windowReachedEndByAccount[$accountId]) && $accConsulted >= count($shippingIds))
                        ? 0
                        : $maxProcessedMinOrderId;

                    Log::channel('meli_orders')->info('ams:refresh-pending-shipments resultado por cuenta', [
                        'run_id' => $runId,
                        'meli_account_id' => $account->id,
                        'meli_user_id' => (string) $account->meli_user_id,
                        'candidates_in_window' => $windowCountByAccount[$accountId] ?? 0,
                        'consulted' => $accConsulted,
                        'updated_rows' => $accUpdated,
                        'transitioned_to_ready_to_print' => $accTransitioned,
                        'errors' => $accErrors,
                        'http_requests' => $accHttp,
                        'rate_limited' => $accRateLimited,
                        'next_cursor_id' => $accountCursors[$accountId],
                    ]);
                } catch (\Throwable $accountException) {
                    $totalErrors++;
                    Log::channel('meli_orders')->error('ams:refresh-pending-shipments excepción inesperada en cuenta', [
                        'run_id' => $runId,
                        'meli_account_id' => $accountId,
                        'error' => $healthStore->sanitize($accountException->getMessage()),
                    ]);
                }
            }

            $rotationStore->save($rotationState);
            $rotationStore->saveAccountCursors($accountCursors);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $remainingPending = max(0, $totalScannedCandidates - $totalTransitioned);

            // Diferenciar explícitamente ejecución completa vs presupuesto agotado / parcial / fallida.
            $status = match (true) {
                $totalErrors === 0 && ! $rateLimitedAny && ! $budgetExhausted => MeliOrderSyncHealthStore::STATUS_SUCCESS,
                ($totalConsulted > $totalErrors) || ($totalConsulted > 0 && $budgetExhausted) => MeliOrderSyncHealthStore::STATUS_PARTIAL,
                default => MeliOrderSyncHealthStore::STATUS_FAILED,
            };

            $summary = [
                'run_id' => $runId,
                'status' => $status,
                'candidates' => $totalScannedCandidates,
                'selected' => $totalSelected,
                'consulted' => $totalConsulted,
                'updated' => $totalUpdated,
                'transitioned_to_ready_to_print' => $totalTransitioned,
                'errors' => $totalErrors,
                'http_requests' => $totalHttpUsed,
                'http_budget' => $maxHttp,
                'budget_exhausted' => $budgetExhausted,
                'rate_limited' => $rateLimitedAny,
                'remaining_pending' => $remainingPending,
                'duration_ms' => $durationMs,
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ];

            $healthStore->recordPendingShipmentsRun($summary);
            Log::channel('meli_orders')->info('ams:refresh-pending-shipments resumen de corrida', $summary);

            $this->info(sprintf(
                'Reconciliación envíos pendientes [%s]: candidatos_ventana=%d, consultados=%d/%d, actualizados=%d, liberados_ready_to_print=%d, errores=%d, http=%d/%d%s, duración=%d ms.',
                $status,
                $totalScannedCandidates,
                $totalConsulted,
                $totalSelected,
                $totalUpdated,
                $totalTransitioned,
                $totalErrors,
                $totalHttpUsed,
                $maxHttp,
                $budgetExhausted ? ' [PRESUPUESTO AGOTADO]' : '',
                $durationMs
            ));

            return $status === MeliOrderSyncHealthStore::STATUS_SUCCESS
                ? self::SUCCESS
                : self::FAILURE;
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Best-effort.
            }
        }
    }

    /**
     * Paginación keyset acotada por cuenta (`HAVING MIN(id) > $cursorId LIMIT $scanLimit`)
     * + inyección acotada de `dueRetryShippingIds` verificados aún pendientes en BD.
     *
     * Nunca carga todo el universo de `meli_orders` en memoria.
     *
     * @param  list<string>  $dueRetryShippingIds
     * @return array{candidates: list<array{shipping_id: string, min_order_id: int}>, reached_end: bool}
     */
    private function fetchBoundedCandidatesForAccount(
        int $accountId,
        int $cursorId,
        int $scanLimit,
        array $dueRetryShippingIds = []
    ): array {
        $seen = [];
        $candidates = [];
        $reachedEnd = false;

        // 1) Inyectar hasta 10 reintentos con backoff vencido (verificando que sigan pendientes en BD)
        $dueSlice = array_slice($dueRetryShippingIds, 0, 10);
        if ($dueSlice !== []) {
            $dueRows = $this->basePendingCandidatesQuery($accountId)
                ->whereIn('shipping_id', $dueSlice)
                ->groupBy('shipping_id')
                ->orderBy('min_order_id')
                ->limit(10)
                ->get();

            foreach ($dueRows as $row) {
                $sid = trim((string) ($row->shipping_id ?? ''));
                if ($sid !== '' && ! isset($seen[$sid])) {
                    $seen[$sid] = true;
                    $candidates[] = ['shipping_id' => $sid, 'min_order_id' => (int) ($row->min_order_id ?? 0)];
                }
            }
        }

        // 2) Escaneo keyset acotado desde cursor > $cursorId
        $remaining = max(1, $scanLimit - count($candidates));
        $forwardQuery = $this->basePendingCandidatesQuery($accountId)
            ->groupBy('shipping_id')
            ->orderBy('min_order_id')
            ->limit($remaining);

        if ($cursorId > 0) {
            $forwardQuery->havingRaw('MIN(id) > ?', [$cursorId]);
        }

        $forwardRows = $forwardQuery->get();
        foreach ($forwardRows as $row) {
            $sid = trim((string) ($row->shipping_id ?? ''));
            if ($sid !== '' && ! isset($seen[$sid])) {
                $seen[$sid] = true;
                $candidates[] = ['shipping_id' => $sid, 'min_order_id' => (int) ($row->min_order_id ?? 0)];
            }
        }

        if ($forwardRows->count() < $remaining) {
            $reachedEnd = true;

            // 3) Si el cursor estaba avanzado y llegamos al final, envolver desde el inicio con límite acotado
            if ($cursorId > 0) {
                $wrapLimit = max(0, $scanLimit - count($candidates));
                if ($wrapLimit > 0) {
                    $wrapRows = $this->basePendingCandidatesQuery($accountId)
                        ->groupBy('shipping_id')
                        ->havingRaw('MIN(id) <= ?', [$cursorId])
                        ->orderBy('min_order_id')
                        ->limit($wrapLimit)
                        ->get();

                    foreach ($wrapRows as $row) {
                        $sid = trim((string) ($row->shipping_id ?? ''));
                        if ($sid !== '' && ! isset($seen[$sid])) {
                            $seen[$sid] = true;
                            $candidates[] = ['shipping_id' => $sid, 'min_order_id' => (int) ($row->min_order_id ?? 0)];
                        }
                    }
                }
            }
        }

        return [
            'candidates' => $candidates,
            'reached_end' => $reachedEnd,
        ];
    }

    private function basePendingCandidatesQuery(int $accountId): Builder
    {
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        $jsonShipRawStatus = $isSqlite
            ? "LOWER(TRIM(COALESCE(json_extract(shipping_raw, '$.status'), '')))"
            : "LOWER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(shipping_raw, '$.status')), '')))";
        $jsonRawShipStatus = $isSqlite
            ? "LOWER(TRIM(COALESCE(json_extract(raw, '$.shipping.status'), '')))"
            : "LOWER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(raw, '$.shipping.status')), '')))";
        $jsonShipRawSubstatus = $isSqlite
            ? "LOWER(TRIM(COALESCE(json_extract(shipping_raw, '$.substatus'), '')))"
            : "LOWER(TRIM(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(shipping_raw, '$.substatus')), '')))";

        $terminalStatusesSql = "'".implode("','", self::TERMINAL_STATUSES)."'";
        $terminalSubstatusesSql = "'".implode("','", self::TERMINAL_SUBSTATUSES)."'";
        $preLabelSubstatusesSql = "'".implode("','", self::READY_TO_SHIP_PRE_LABEL_SUBSTATUSES)."'";

        return DB::table('meli_orders')
            ->select(
                'shipping_id',
                DB::raw('MIN(id) as min_order_id')
            )
            ->where('meli_account_id', $accountId)
            ->whereIn('status', ['paid', 'PAID', 'Paid'])
            ->whereNotNull('shipping_id')
            ->where('shipping_id', '!=', '')
            ->where(function ($q): void {
                $q->whereNull('shipping_mode')
                    ->orWhereNotIn('shipping_mode', ['fulfillment', 'full', 'FULFILLMENT', 'FULL']);
            })
            ->where(function ($q): void {
                $q->whereNull('shipping_logistic_type')
                    ->orWhereNotIn('shipping_logistic_type', ['fulfillment', 'full', 'FULFILLMENT', 'FULL']);
            })
            ->where(function ($q) use (
                $jsonShipRawStatus,
                $jsonRawShipStatus,
                $jsonShipRawSubstatus,
                $terminalStatusesSql,
                $terminalSubstatusesSql,
                $preLabelSubstatusesSql
            ): void {
                $q->where(function ($pending) use ($terminalSubstatusesSql): void {
                    $pending->whereIn('shipping_status', ['pending', 'handling', 'PENDING', 'HANDLING'])
                        ->where(function ($sub) use ($terminalSubstatusesSql): void {
                            $sub->whereNull('shipping_substatus')
                                ->orWhere('shipping_substatus', '')
                                ->orWhereRaw("LOWER(TRIM(shipping_substatus)) NOT IN ({$terminalSubstatusesSql})");
                        });
                })
                ->orWhere(function ($preLabel) use ($preLabelSubstatusesSql): void {
                    $preLabel->whereIn('shipping_status', ['ready_to_ship', 'READY_TO_SHIP'])
                        ->where(function ($sub) use ($preLabelSubstatusesSql): void {
                            $sub->whereNull('shipping_substatus')
                                ->orWhere('shipping_substatus', '')
                                ->orWhereRaw("LOWER(TRIM(shipping_substatus)) IN ({$preLabelSubstatusesSql})");
                        });
                })
                ->orWhere(function ($legacyNull) use (
                    $jsonShipRawStatus,
                    $jsonRawShipStatus,
                    $jsonShipRawSubstatus,
                    $terminalStatusesSql,
                    $terminalSubstatusesSql,
                    $preLabelSubstatusesSql
                ): void {
                    $legacyNull->where(function ($emptyCol): void {
                        $emptyCol->whereNull('shipping_status')
                            ->orWhere('shipping_status', '');
                    })
                    ->whereRaw("COALESCE(NULLIF({$jsonShipRawStatus}, ''), {$jsonRawShipStatus}) NOT IN ({$terminalStatusesSql})")
                    ->where(function ($jsonMatch) use (
                        $jsonShipRawStatus,
                        $jsonRawShipStatus,
                        $jsonShipRawSubstatus,
                        $preLabelSubstatusesSql
                    ): void {
                        $jsonMatch->whereRaw("COALESCE(NULLIF({$jsonShipRawStatus}, ''), {$jsonRawShipStatus}) IN ('pending', 'handling')")
                            ->orWhereRaw("(COALESCE(NULLIF({$jsonShipRawStatus}, ''), {$jsonRawShipStatus}) = 'ready_to_ship' AND ({$jsonShipRawSubstatus} = '' OR {$jsonShipRawSubstatus} IN ({$preLabelSubstatusesSql})))");
                    })
                    ->whereRaw("({$jsonShipRawSubstatus} = '' OR {$jsonShipRawSubstatus} NOT IN ({$terminalSubstatusesSql}))");
                });
            });
    }

    /**
     * @param  array<int, list<string>>  $prioritizedByAccount
     * @return array<int, list<string>>
     */
    private function selectRoundRobinBatch(array $prioritizedByAccount, int $max): array
    {
        $queues = $prioritizedByAccount;
        ksort($queues);

        $selected = [];
        $picked = 0;

        while ($picked < $max && $queues !== []) {
            foreach (array_keys($queues) as $accountId) {
                if ($picked >= $max) {
                    break;
                }

                $next = array_shift($queues[$accountId]);
                if ($next === null) {
                    unset($queues[$accountId]);

                    continue;
                }

                $selected[$accountId][] = $next;
                $picked++;

                if ($queues[$accountId] === []) {
                    unset($queues[$accountId]);
                }
            }
        }

        ksort($selected);

        return $selected;
    }
}
