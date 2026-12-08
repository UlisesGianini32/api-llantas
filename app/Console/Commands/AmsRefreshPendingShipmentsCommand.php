<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use App\Services\MercadoLibre\PendingShipmentsRotationStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * R4.4.1 — Reconciliación automática de envíos pendientes (pending/buffered y predespacho).
 *
 * Consulta GET /shipments/{id} de forma secuencial, multicuenta y con rotación justa
 * persistente para detectar cuándo Mercado Libre libera la etiqueta (`ready_to_print`)
 * de pedidos pagados de cualquier antigüedad sin modificar estados artificialmente.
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
                            {--max-http= : Presupuesto máximo de solicitudes HTTP incluyendo reintentos}';

    protected $description = 'Reconcilia envíos pendientes (pending/buffered y predespacho) contra Mercado Libre con rotación justa multicuenta.';

    public function handle(
        MeliOrderSyncService $sync,
        MeliAccountApiClient $apiClient,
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

            $maxShipments = ($rawMax !== null && trim((string) $rawMax) !== '')
                ? max(1, min(150, (int) $rawMax))
                : max(1, (int) config('scheduler.pending_shipments_max', 30));

            $maxHttp = ($rawMaxHttp !== null && trim((string) $rawMaxHttp) !== '')
                ? max(5, min(300, (int) $rawMaxHttp))
                : max(5, (int) config('scheduler.pending_shipments_max_http_requests', 60));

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
            $prioritizedByAccount = [];
            $totalCandidatesByAccount = [];

            foreach ($accounts as $accountId => $account) {
                $candidates = $this->fetchPendingCandidatesForAccount((int) $accountId);
                $totalCandidatesByAccount[(int) $accountId] = count($candidates);

                if ($candidates === []) {
                    continue;
                }

                $ordered = $rotationStore->prioritizeAccountCandidates((int) $accountId, $candidates, $rotationState);
                if ($ordered !== []) {
                    $prioritizedByAccount[(int) $accountId] = $ordered;
                }
            }

            $totalCandidates = array_sum($totalCandidatesByAccount);

            if ($prioritizedByAccount === []) {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $healthStore->recordPendingShipmentsRun([
                    'status' => MeliOrderSyncHealthStore::STATUS_SUCCESS,
                    'candidates' => $totalCandidates,
                    'consulted' => 0,
                    'updated' => 0,
                    'transitioned_to_ready_to_print' => 0,
                    'errors' => 0,
                    'http_requests' => 0,
                    'remaining_pending' => $totalCandidates,
                    'duration_ms' => $durationMs,
                ]);
                $this->info('No hay envíos pendientes elegibles por reconciliar en este ciclo.');

                return self::SUCCESS;
            }

            $selectedByAccount = $this->selectRoundRobinBatch($prioritizedByAccount, $maxShipments);

            $delayUs = max(0, (int) config('ams_colecta.refresh_shipments_delay_micros', 80000));
            $totalConsulted = 0;
            $totalUpdated = 0;
            $totalTransitioned = 0;
            $totalErrors = 0;
            $totalHttpUsed = 0;
            $rateLimitedAny = false;
            $budgetExhausted = false;

            foreach ($selectedByAccount as $accountId => $shippingIds) {
                if ($totalHttpUsed >= $maxHttp) {
                    $budgetExhausted = true;
                    break;
                }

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

                foreach ($shippingIds as $shippingId) {
                    if ($totalHttpUsed >= $maxHttp) {
                        $budgetExhausted = true;
                        break;
                    }

                    $report = $sync->refreshSingleShipmentWithReport(
                        user: $apiUser,
                        shippingId: $shippingId,
                        expectedMeliAccountId: (int) $account->id,
                        maxAttempts: 2,
                    );

                    $accConsulted++;
                    $totalConsulted++;
                    $accHttp += $report['http_requests'];
                    $totalHttpUsed += $report['http_requests'];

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
                        $rotationStore->recordFailure($rotationState, (int) $account->id, $shippingId);
                        $accErrors++;
                        $totalErrors++;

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

                    if ($delayUs > 0) {
                        usleep($delayUs);
                    }
                }

                Log::channel('meli_orders')->info('ams:refresh-pending-shipments resultado por cuenta', [
                    'run_id' => $runId,
                    'meli_account_id' => $account->id,
                    'meli_user_id' => (string) $account->meli_user_id,
                    'candidates' => $totalCandidatesByAccount[$accountId] ?? 0,
                    'consulted' => $accConsulted,
                    'updated_rows' => $accUpdated,
                    'transitioned_to_ready_to_print' => $accTransitioned,
                    'errors' => $accErrors,
                    'http_requests' => $accHttp,
                    'rate_limited' => $accRateLimited,
                ]);
            }

            $rotationStore->save($rotationState);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $remainingPending = max(0, $totalCandidates - $totalTransitioned);
            $status = match (true) {
                $totalErrors === 0 && ! $rateLimitedAny => MeliOrderSyncHealthStore::STATUS_SUCCESS,
                $totalConsulted > $totalErrors => MeliOrderSyncHealthStore::STATUS_PARTIAL,
                default => MeliOrderSyncHealthStore::STATUS_FAILED,
            };

            $summary = [
                'run_id' => $runId,
                'status' => $status,
                'candidates' => $totalCandidates,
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
                'Reconciliación envíos pendientes [%s]: candidatos=%d, consultados=%d, actualizados=%d, liberados_ready_to_print=%d, errores=%d, http=%d/%d, duración=%d ms.',
                $status,
                $totalCandidates,
                $totalConsulted,
                $totalUpdated,
                $totalTransitioned,
                $totalErrors,
                $totalHttpUsed,
                $maxHttp,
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
     * Consulta candidatos pendientes de despacho para una cuenta usando índices existentes
     * (`meli_orders_account_status_index`) y evitando escaneos JSON sobre órdenes terminales.
     *
     * @return list<array{shipping_id: string, min_order_id: int}>
     */
    private function fetchPendingCandidatesForAccount(int $accountId): array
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

        $rows = DB::table('meli_orders')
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
                // 1. Estado normalizado pending / handling (no terminal)
                $q->where(function ($pending) use ($terminalSubstatusesSql): void {
                    $pending->whereIn('shipping_status', ['pending', 'handling', 'PENDING', 'HANDLING'])
                        ->where(function ($sub) use ($terminalSubstatusesSql): void {
                            $sub->whereNull('shipping_substatus')
                                ->orWhere('shipping_substatus', '')
                                ->orWhereRaw("LOWER(TRIM(shipping_substatus)) NOT IN ({$terminalSubstatusesSql})");
                        });
                })
                // 2. Estado normalizado ready_to_ship en subestado previo a etiqueta disponible (buffered, invoice_pending, etc.)
                ->orWhere(function ($preLabel) use ($preLabelSubstatusesSql): void {
                    $preLabel->whereIn('shipping_status', ['ready_to_ship', 'READY_TO_SHIP'])
                        ->where(function ($sub) use ($preLabelSubstatusesSql): void {
                            $sub->whereNull('shipping_substatus')
                                ->orWhere('shipping_substatus', '')
                                ->orWhereRaw("LOWER(TRIM(shipping_substatus)) IN ({$preLabelSubstatusesSql})");
                        });
                })
                // 3. Fallback JSON SOLO cuando la columna normalizada shipping_status está vacía/nula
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
                        $terminalSubstatusesSql,
                        $preLabelSubstatusesSql
                    ): void {
                        $jsonMatch->whereRaw("COALESCE(NULLIF({$jsonShipRawStatus}, ''), {$jsonRawShipStatus}) IN ('pending', 'handling')")
                            ->orWhereRaw("(COALESCE(NULLIF({$jsonShipRawStatus}, ''), {$jsonRawShipStatus}) = 'ready_to_ship' AND ({$jsonShipRawSubstatus} = '' OR {$jsonShipRawSubstatus} IN ({$preLabelSubstatusesSql})))");
                    })
                    ->whereRaw("({$jsonShipRawSubstatus} = '' OR {$jsonShipRawSubstatus} NOT IN ({$terminalSubstatusesSql}))");
                });
            })
            ->groupBy('shipping_id')
            ->orderBy('min_order_id')
            ->get();

        $candidates = [];
        foreach ($rows as $row) {
            $sid = trim((string) ($row->shipping_id ?? ''));
            if ($sid !== '') {
                $candidates[] = [
                    'shipping_id' => $sid,
                    'min_order_id' => (int) ($row->min_order_id ?? 0),
                ];
            }
        }

        return $candidates;
    }

    /**
     * Reparto equitativo round-robin entre cuentas hasta el tope `$max`.
     *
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
