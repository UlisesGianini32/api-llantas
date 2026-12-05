<?php

namespace App\Services\Profitability;

use App\Models\FinancialSourceEvent;
use App\Models\FinancialSyncRun;
use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Services\MercadoLibre\MeliAccountApiClient;
use App\Services\MercadoLibre\MeliApiRequestException;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;

class MeliFinancialEventSyncService
{
    public function __construct(
        private readonly MeliAccountApiClient $apiClient,
        private readonly MeliBillingNormalizer $normalizer,
        private readonly MeliOrderReconciliationCalculator $calculator,
    ) {}

    /**
     * Ejecuta sincronización controlada de eventos financieros ML en lotes pequeños.
     *
     * @param  array{
     *   account?: int|null,
     *   order_id?: string|null,
     *   days?: int,
     *   max?: int,
     *   delay_ms?: int,
     *   max_http_requests?: int|null,
     *   dry_run?: bool
     * }  $options
     * @return array<string, mixed>
     */
    public function sync(array $options = []): array
    {
        $accountId = isset($options['account']) && $options['account'] !== null ? (int) $options['account'] : null;
        $orderId = isset($options['order_id']) && trim((string) $options['order_id']) !== '' ? trim((string) $options['order_id']) : null;
        $days = max(1, min(365, (int) ($options['days'] ?? 30)));
        $maxOrders = max(1, min(200, (int) ($options['max'] ?? 20)));
        $delayMs = max(0, min(5000, (int) ($options['delay_ms'] ?? 250)));
        $maxHttpRequests = isset($options['max_http_requests']) && $options['max_http_requests'] !== null
            ? max(1, min(600, (int) $options['max_http_requests']))
            : max(30, min(600, $maxOrders * 6));
        $dryRun = (bool) ($options['dry_run'] ?? false);
        $hasLedgerTables = Schema::hasTable('financial_source_events')
            && Schema::hasTable('meli_order_financial_reconciliations')
            && Schema::hasTable('financial_sync_runs');

        if (! $dryRun && ! $hasLedgerTables) {
            return [
                'status' => 'schema_missing',
                'dry_run' => false,
                'message' => 'Las tablas del ledger financiero aún no existen. Ejecute las migraciones primero.',
                'orders_selected' => 0,
                'orders_processed' => 0,
                'events_created' => 0,
                'events_skipped_idempotent' => 0,
                'links_created' => 0,
                'http_requests_count' => 0,
                'http_206_count' => 0,
                'http_429_count' => 0,
                'errors_count' => 1,
                'notes' => ['Tablas del ledger no migradas.'],
                'run_id' => null,
            ];
        }

        // En dry-run NO adquirir Cache::lock para garantizar 0 escrituras en BD incluso con CACHE_STORE=database.
        $lock = null;
        if (! $dryRun) {
            $lockKey = 'profitability:sync-financial-events:'.($accountId !== null ? "account:{$accountId}" : 'all');
            $lock = Cache::lock($lockKey, 300);

            if (! $lock->get()) {
                return [
                    'status' => 'locked',
                    'dry_run' => false,
                    'message' => 'Ya existe una sincronización financiera en ejecución para este alcance.',
                    'orders_selected' => 0,
                    'orders_processed' => 0,
                    'events_created' => 0,
                    'events_skipped_idempotent' => 0,
                    'links_created' => 0,
                    'http_requests_count' => 0,
                    'http_206_count' => 0,
                    'http_429_count' => 0,
                    'errors_count' => 0,
                    'run_id' => null,
                ];
            }
        }

        $startedAt = Carbon::now();
        $run = null;

        $stats = [
            'status' => 'completed',
            'dry_run' => $dryRun,
            'orders_selected' => 0,
            'orders_processed' => 0,
            'events_created' => 0,
            'events_skipped_idempotent' => 0,
            'links_created' => 0,
            'http_requests_count' => 0,
            'http_206_count' => 0,
            'http_429_count' => 0,
            'errors_count' => 0,
            'notes' => [],
            'run_id' => null,
        ];

        try {
            if (! $dryRun) {
                $run = FinancialSyncRun::query()->create([
                    'meli_account_id' => $accountId,
                    'status' => 'running',
                    'dry_run' => false,
                    'options' => [
                        'account' => $accountId,
                        'order_id' => $orderId,
                        'days' => $days,
                        'max' => $maxOrders,
                        'delay_ms' => $delayMs,
                        'max_http_requests' => $maxHttpRequests,
                    ],
                    'started_at' => $startedAt,
                ]);
                $stats['run_id'] = $run->id;
            }

            $ordersQuery = MeliOrder::query()
                ->with(['meliAccount', 'claims'])
                ->whereNotNull('meli_account_id')
                ->whereNotNull('order_id');

            if ($accountId !== null) {
                $ordersQuery->where('meli_account_id', $accountId);
            }

            if ($orderId !== null) {
                $ordersQuery->where('order_id', $orderId);
            } else {
                $ordersQuery->where('created_at', '>=', Carbon::now()->subDays($days));
            }

            $orders = $ordersQuery
                ->orderByDesc('id')
                ->limit($maxOrders)
                ->get();

            $stats['orders_selected'] = $orders->count();

            $blockedAccounts = [];
            $budgetReached = false;
            $rateLimited = false;

            foreach ($orders as $order) {
                if ($rateLimited || $budgetReached) {
                    break;
                }

                $account = $order->meliAccount;
                if (! $account instanceof MeliAccount) {
                    $stats['errors_count']++;
                    $stats['notes'][] = "Orden {$order->order_id}: sin cuenta MeliAccount asociada.";

                    continue;
                }

                if (isset($blockedAccounts[$account->id])) {
                    $stats['notes'][] = "Orden {$order->order_id}: cuenta {$account->id} bloqueada por error de autenticación previo.";

                    continue;
                }

                if (! filled($account->access_token)) {
                    $blockedAccounts[$account->id] = true;
                    $stats['errors_count']++;
                    $stats['notes'][] = "Cuenta {$account->id}: sin access_token configurado.";

                    continue;
                }

                // En dry-run jamás renovar tokens OAuth ni escribir en BD.
                if (! $dryRun) {
                    try {
                        $this->apiClient->ensureFreshAccessToken($account);
                    } catch (\Throwable $e) {
                        $blockedAccounts[$account->id] = true;
                        $stats['errors_count']++;
                        $stats['notes'][] = "Cuenta {$account->id}: error al validar token ({$e->getMessage()}).";

                        continue;
                    }
                }

                $observedAt = Carbon::now();
                $orderIncomplete = false;
                $orderMeta = [];
                $plannedEvents = [];

                // 1) GET /billing/integration/group/ML/order/details
                $billingRes = $this->controlledGet(
                    account: $account,
                    path: '/billing/integration/group/ML/order/details',
                    query: ['order_ids' => (string) $order->order_id],
                    dryRun: $dryRun,
                    delayMs: $delayMs,
                    maxHttpRequests: $maxHttpRequests,
                    stats: $stats,
                    blockedAccounts: $blockedAccounts,
                    rateLimited: $rateLimited,
                    budgetReached: $budgetReached,
                );

                if ($billingRes['status'] === 200 || $billingRes['status'] === 206) {
                    if ($billingRes['status'] === 206) {
                        $orderIncomplete = true;
                        $orderMeta['billing_http_206'] = true;
                    }

                    $billingData = is_array($billingRes['json']) ? $billingRes['json'] : [];
                    $existingTaxState = $this->loadExistingTaxRefundState($account->id, (string) $order->order_id);
                    $billingEvents = $this->normalizer->normalizeOrderDetails(
                        account: $account,
                        order: $order,
                        responsePayload: $billingData,
                        observedAt: $observedAt,
                        existingTaxRefundState: $existingTaxState,
                    );

                    if ($billingEvents === []) {
                        $orderMeta['billing_empty'] = true;
                    }

                    foreach ($billingEvents as $ev) {
                        $plannedEvents[] = $ev;
                    }
                } elseif (! $rateLimited && ! $budgetReached) {
                    $orderIncomplete = true;
                    $orderMeta['billing_http_status'] = $billingRes['status'];
                }

                // 2) GET /shipments/{shipping_id}/costs (si hay shipping_id)
                $shippingId = $this->resolveShippingId($order);
                if ($shippingId !== null && ! $rateLimited && ! $budgetReached && ! isset($blockedAccounts[$account->id])) {
                    $shipRes = $this->controlledGet(
                        account: $account,
                        path: "/shipments/{$shippingId}/costs",
                        query: [],
                        dryRun: $dryRun,
                        delayMs: $delayMs,
                        maxHttpRequests: $maxHttpRequests,
                        stats: $stats,
                        blockedAccounts: $blockedAccounts,
                        rateLimited: $rateLimited,
                        budgetReached: $budgetReached,
                    );

                    if ($shipRes['status'] === 200 || $shipRes['status'] === 206) {
                        if ($shipRes['status'] === 206) {
                            $orderIncomplete = true;
                            $orderMeta['shipment_costs_http_206'] = true;
                        }

                        $shipEvent = $this->buildShipmentCostsEvent(
                            account: $account,
                            order: $order,
                            shippingId: $shippingId,
                            payload: is_array($shipRes['json']) ? $shipRes['json'] : [],
                            observedAt: $observedAt,
                        );
                        if ($shipEvent !== null) {
                            $plannedEvents[] = $shipEvent;
                        }
                    } elseif (! $rateLimited && ! $budgetReached) {
                        $orderIncomplete = true;
                        $orderMeta['shipment_costs_http_status'] = $shipRes['status'];
                    }
                }

                // 3) Reclamos y devoluciones (post-purchase v1/v2)
                $claimIds = $this->extractClaimIds($order);
                foreach ($claimIds as $claimId) {
                    if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                        break;
                    }

                    // 3a) GET /post-purchase/v1/claims/{claim_id}
                    $claimRes = $this->controlledGet(
                        account: $account,
                        path: "/post-purchase/v1/claims/{$claimId}",
                        query: [],
                        dryRun: $dryRun,
                        delayMs: $delayMs,
                        maxHttpRequests: $maxHttpRequests,
                        stats: $stats,
                        blockedAccounts: $blockedAccounts,
                        rateLimited: $rateLimited,
                        budgetReached: $budgetReached,
                    );

                    if ($claimRes['status'] === 200 || $claimRes['status'] === 206) {
                        if ($claimRes['status'] === 206) {
                            $orderIncomplete = true;
                        }
                        $claimEvent = $this->buildClaimEvent(
                            account: $account,
                            order: $order,
                            claimId: $claimId,
                            payload: is_array($claimRes['json']) ? $claimRes['json'] : [],
                            observedAt: $observedAt,
                        );
                        if ($claimEvent !== null) {
                            $plannedEvents[] = $claimEvent;
                        }
                    } elseif ($claimRes['status'] !== 404 && ! $rateLimited && ! $budgetReached) {
                        $orderIncomplete = true;
                    }

                    if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                        break;
                    }

                    // 3b) GET /post-purchase/v1/claims/{claim_id}/charges/return-cost
                    $retCostRes = $this->controlledGet(
                        account: $account,
                        path: "/post-purchase/v1/claims/{$claimId}/charges/return-cost",
                        query: [],
                        dryRun: $dryRun,
                        delayMs: $delayMs,
                        maxHttpRequests: $maxHttpRequests,
                        stats: $stats,
                        blockedAccounts: $blockedAccounts,
                        rateLimited: $rateLimited,
                        budgetReached: $budgetReached,
                    );

                    if ($retCostRes['status'] === 200 || $retCostRes['status'] === 206) {
                        if ($retCostRes['status'] === 206) {
                            $orderIncomplete = true;
                        }
                        $retCostEvent = $this->buildReturnCostEvent(
                            account: $account,
                            order: $order,
                            claimId: $claimId,
                            payload: is_array($retCostRes['json']) ? $retCostRes['json'] : [],
                            observedAt: $observedAt,
                        );
                        if ($retCostEvent !== null) {
                            $plannedEvents[] = $retCostEvent;
                        }
                    } elseif ($retCostRes['status'] === 404) {
                        $orderMeta['return_cost_404'] = true;
                    } elseif (! $rateLimited && ! $budgetReached) {
                        $orderIncomplete = true;
                    }

                    if ($rateLimited || $budgetReached || isset($blockedAccounts[$account->id])) {
                        break;
                    }

                    // 3c) GET /post-purchase/v2/claims/{claim_id}/returns
                    $returnsRes = $this->controlledGet(
                        account: $account,
                        path: "/post-purchase/v2/claims/{$claimId}/returns",
                        query: [],
                        dryRun: $dryRun,
                        delayMs: $delayMs,
                        maxHttpRequests: $maxHttpRequests,
                        stats: $stats,
                        blockedAccounts: $blockedAccounts,
                        rateLimited: $rateLimited,
                        budgetReached: $budgetReached,
                    );

                    if ($returnsRes['status'] === 200 || $returnsRes['status'] === 206) {
                        if ($returnsRes['status'] === 206) {
                            $orderIncomplete = true;
                        }
                        $returnsEvent = $this->buildReturnsV2Event(
                            account: $account,
                            order: $order,
                            claimId: $claimId,
                            payload: is_array($returnsRes['json']) ? $returnsRes['json'] : [],
                            observedAt: $observedAt,
                        );
                        if ($returnsEvent !== null) {
                            $plannedEvents[] = $returnsEvent;
                        }
                    } elseif ($returnsRes['status'] === 404) {
                        // Normal en reclamos abiertos sin devolución creada (Caso A).
                        $orderMeta['returns_v2_404'] = true;
                    } elseif (! $rateLimited && ! $budgetReached) {
                        $orderIncomplete = true;
                    }
                }

                // Persistir eventos de forma atómica por orden (solo si NO es dry-run)
                if (! $dryRun) {
                    $txResult = DB::transaction(function () use ($plannedEvents, $order, $orderIncomplete, $observedAt, $orderMeta): array {
                        $created = 0;
                        $skipped = 0;

                        foreach ($plannedEvents as $eventData) {
                            $event = FinancialSourceEvent::query()->firstOrCreate(
                                ['idempotency_key' => $eventData['idempotency_key']],
                                $eventData,
                            );

                            if ($event->wasRecentlyCreated) {
                                $created++;
                            } else {
                                $skipped++;
                            }
                        }

                        $calc = $this->calculator->recalculateForOrder(
                            order: $order,
                            hasIncompleteSourceData: $orderIncomplete,
                            syncedAt: $observedAt,
                            extraMeta: $orderMeta,
                        );

                        return [
                            'created' => $created,
                            'skipped' => $skipped,
                            'links_created' => $calc['links_created'],
                        ];
                    });

                    $stats['events_created'] += $txResult['created'];
                    $stats['events_skipped_idempotent'] += $txResult['skipped'];
                    $stats['links_created'] += $txResult['links_created'];
                } else {
                    foreach ($plannedEvents as $eventData) {
                        $exists = $hasLedgerTables && FinancialSourceEvent::query()
                            ->where('idempotency_key', $eventData['idempotency_key'])
                            ->exists();
                        if ($exists) {
                            $stats['events_skipped_idempotent']++;
                        } else {
                            $stats['events_created']++;
                        }
                    }
                }

                $stats['orders_processed']++;
            }

            if ($rateLimited) {
                $stats['status'] = 'rate_limited';
            } elseif ($budgetReached) {
                $stats['status'] = 'budget_reached';
            } elseif ($stats['errors_count'] > 0) {
                $stats['status'] = 'completed_with_errors';
            }

            if ($run !== null) {
                $run->forceFill([
                    'status' => $stats['status'],
                    'orders_selected' => $stats['orders_selected'],
                    'orders_processed' => $stats['orders_processed'],
                    'events_created' => $stats['events_created'],
                    'events_skipped_idempotent' => $stats['events_skipped_idempotent'],
                    'links_created' => $stats['links_created'],
                    'http_requests_count' => $stats['http_requests_count'],
                    'http_206_count' => $stats['http_206_count'],
                    'http_429_count' => $stats['http_429_count'],
                    'errors_count' => $stats['errors_count'],
                    'notes' => array_slice($stats['notes'], 0, 50),
                    'finished_at' => Carbon::now(),
                ])->save();
            }

            return $stats;
        } finally {
            $lock?->release();
        }
    }

    /**
     * Ejecuta un GET acotado respetando presupuesto HTTP, delay, 429 y modo dry-run sin refresh.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $stats
     * @param  array<int, bool>  $blockedAccounts
     * @return array{status: int, json: mixed}
     */
    private function controlledGet(
        MeliAccount $account,
        string $path,
        array $query,
        bool $dryRun,
        int $delayMs,
        int $maxHttpRequests,
        array &$stats,
        array &$blockedAccounts,
        bool &$rateLimited,
        bool &$budgetReached,
    ): array {
        if ($stats['http_requests_count'] >= $maxHttpRequests) {
            $budgetReached = true;
            $stats['notes'][] = "Presupuesto máximo de solicitudes HTTP alcanzado ({$maxHttpRequests}).";

            return ['status' => 0, 'json' => null];
        }

        if ($stats['http_requests_count'] > 0 && $delayMs > 0) {
            Sleep::usleep($delayMs * 1000);
        }

        $stats['http_requests_count']++;

        try {
            /** @var Response $response */
            $response = $dryRun
                ? $this->apiClient->getReadOnly($account, $path, $query, maxAttempts: 1)
                : $this->apiClient->request(
                    account: $account,
                    method: 'get',
                    path: $path,
                    payload: $query,
                    refreshAfterUnauthorized: true,
                    maxAttempts: 1,
                );

            $status = $response->status();
            if ($status === 206) {
                $stats['http_206_count']++;
            }

            return [
                'status' => $status,
                'json' => $response->json(),
            ];
        } catch (MeliApiRequestException $e) {
            $status = $e->httpStatus();

            if ($status === 429) {
                $stats['http_429_count']++;
                $stats['errors_count']++;
                $rateLimited = true;
                $stats['notes'][] = "HTTP 429 en {$path}: ejecución detenida de forma segura.";
            } elseif ($status === 401 || $status === 403) {
                $stats['errors_count']++;
                $blockedAccounts[$account->id] = true;
                $stats['notes'][] = "HTTP {$status} en {$path} para cuenta {$account->id}: cuenta pausada en esta corrida.";
            } elseif ($status !== 404) {
                $stats['errors_count']++;
                $stats['notes'][] = "HTTP {$status} en {$path}: ".$this->apiClient->sanitizeMessage($e->getMessage());
            }

            return ['status' => $status, 'json' => null];
        } catch (\Throwable $e) {
            $stats['errors_count']++;
            $stats['notes'][] = "Error en {$path}: ".$this->apiClient->sanitizeMessage($e->getMessage());

            return ['status' => 0, 'json' => null];
        }
    }

    /**
     * Carga el estado acumulado de reembolsos fiscales previos para calcular deltas incrementales.
     *
     * @return array<string, array{refunded_cents: int, max_revision: int}>
     */
    private function loadExistingTaxRefundState(int $accountId, string $orderId): array
    {
        if (! Schema::hasTable('financial_source_events')) {
            return [];
        }

        $rows = FinancialSourceEvent::query()
            ->where('meli_account_id', $accountId)
            ->where('order_id', $orderId)
            ->where('source', FinancialSourceEvent::SOURCE_ML_BILLING)
            ->where('movement_type', 'TAX_REFUND')
            ->where('reconciliation_status', '!=', 'superseded_by_repair')
            ->get(['amount_cents', 'revision_number', 'payload']);

        $state = [];
        foreach ($rows as $row) {
            $payload = is_array($row->payload) ? $row->payload : [];
            $baseId = (string) ($payload['tax_base_identity'] ?? '');
            if ($baseId === '') {
                continue;
            }

            if (! isset($state[$baseId])) {
                $state[$baseId] = ['refunded_cents' => 0, 'max_revision' => 0];
            }

            $state[$baseId]['refunded_cents'] += abs((int) $row->amount_cents);
            $state[$baseId]['max_revision'] = max($state[$baseId]['max_revision'], (int) $row->revision_number);
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildShipmentCostsEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $shippingId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $senders = is_array($payload['senders'] ?? null) ? $payload['senders'] : [];
        $sellerCost = 0.0;
        $hasSenderCost = false;

        foreach ($senders as $sender) {
            if (is_array($sender) && isset($sender['cost']) && is_numeric($sender['cost'])) {
                $sellerCost += (float) $sender['cost'];
                $hasSenderCost = true;
            }
        }

        if (! $hasSenderCost && isset($payload['gross_amount']) && is_numeric($payload['gross_amount'])) {
            $sellerCost = (float) $payload['gross_amount'];
            $hasSenderCost = true;
        }

        if (! $hasSenderCost) {
            return null;
        }

        $cents = (int) round($sellerCost * 100);
        [$currencyId, $currencySource] = $this->normalizer->resolveCurrency(
            is_scalar($payload['currency_id'] ?? null) ? (string) $payload['currency_id'] : null,
            $order,
            $account,
        );

        $externalEventId = "shipment_costs:{$shippingId}:{$cents}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_SHIPMENT_COSTS,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $shippingId,
            'claim_id' => null,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_SHIPMENT_COSTS,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'shipping_outbound_informed',
            'movement_type' => 'SHIPMENT_COST',
            'movement_subtype' => 'SENDER_COST',
            'amount_cents' => -abs($cents),
            'raw_amount_cents' => $cents,
            'currency_id' => $currencyId,
            'currency_source' => $currencySource,
            'event_date' => $observedAt,
            'accounting_period' => $observedAt->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => [
                'shipping_id' => $shippingId,
                'sender_cost' => round($sellerCost, 2),
                'gross_amount' => isset($payload['gross_amount']) && is_numeric($payload['gross_amount'])
                    ? round((float) $payload['gross_amount'], 2)
                    : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildClaimEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $claimId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $status = strtolower(trim((string) ($payload['status'] ?? 'unknown')));
        $stage = strtolower(trim((string) ($payload['stage'] ?? 'unknown')));
        $type = strtolower(trim((string) ($payload['type'] ?? 'unknown')));
        $reasonId = trim((string) ($payload['reason_id'] ?? ''));

        $externalEventId = "claim:{$claimId}:{$status}:{$stage}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_CLAIM,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        $eventDate = $this->parseDate($payload['last_updated'] ?? $payload['date_created'] ?? null) ?? $observedAt;

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $this->resolveShippingId($order),
            'claim_id' => $claimId,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_CLAIM,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'claim_state',
            'movement_type' => 'CLAIM_SNAPSHOT',
            'movement_subtype' => strtoupper($status),
            'amount_cents' => 0,
            'raw_amount_cents' => 0,
            'currency_id' => null,
            'currency_source' => null,
            'event_date' => $eventDate,
            'accounting_period' => $eventDate->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => array_filter([
                'claim_id' => $claimId,
                'status' => $status,
                'stage' => $stage,
                'type' => $type,
                'reason_id' => $reasonId !== '' ? $reasonId : null,
                'quantity' => isset($payload['quantity']) && is_numeric($payload['quantity']) ? (int) $payload['quantity'] : null,
            ], static fn ($v) => $v !== null),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildReturnCostEvent(
        MeliAccount $account,
        MeliOrder $order,
        string $claimId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $amount = $payload['amount'] ?? $payload['amount_usd'] ?? null;
        if (! is_numeric($amount)) {
            return null;
        }

        $cents = (int) round((float) $amount * 100);
        [$currencyId, $currencySource] = $this->normalizer->resolveCurrency(
            is_scalar($payload['currency_id'] ?? null) ? (string) $payload['currency_id'] : null,
            $order,
            $account,
        );

        $externalEventId = "return_cost:{$claimId}:{$cents}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_RETURN_COST,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $this->resolveShippingId($order),
            'claim_id' => $claimId,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_RETURN_COST,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'shipping_return_informed',
            'movement_type' => 'RETURN_COST_INFORMED',
            'movement_subtype' => $cents === 0 ? 'ZERO_INFORMED' : 'POSITIVE_INFORMED',
            'amount_cents' => -abs($cents),
            'raw_amount_cents' => $cents,
            'currency_id' => $currencyId,
            'currency_source' => $currencySource,
            'event_date' => $observedAt,
            'accounting_period' => $observedAt->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => [
                'claim_id' => $claimId,
                'amount' => round((float) $amount, 2),
                'currency_id' => $currencyId,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function buildReturnsV2Event(
        MeliAccount $account,
        MeliOrder $order,
        string $claimId,
        array $payload,
        Carbon $observedAt,
    ): ?array {
        $returnStatus = strtolower(trim((string) ($payload['status'] ?? 'unknown')));
        $statusMoney = strtolower(trim((string) ($payload['status_money'] ?? '')));

        $shipmentStatus = '';
        $returnShippingId = null;
        $shipments = is_array($payload['shipments'] ?? null) ? $payload['shipments'] : [];
        if ($shipments !== []) {
            $firstShip = is_array($shipments[0] ?? null) ? $shipments[0] : (is_array($shipments) ? $shipments : []);
            $shipmentStatus = strtolower(trim((string) ($firstShip['status'] ?? '')));
            if (isset($firstShip['shipment_id']) && is_scalar($firstShip['shipment_id'])) {
                $returnShippingId = (string) $firstShip['shipment_id'];
            }
        }

        $returnQuantity = null;
        $ordersNode = is_array($payload['orders'] ?? null) ? $payload['orders'] : [];
        foreach ($ordersNode as $ordNode) {
            if (is_array($ordNode) && isset($ordNode['return_quantity']) && is_numeric($ordNode['return_quantity'])) {
                $returnQuantity = ($returnQuantity ?? 0) + (int) $ordNode['return_quantity'];
            }
        }
        if ($returnQuantity === null && isset($payload['return_quantity']) && is_numeric($payload['return_quantity'])) {
            $returnQuantity = (int) $payload['return_quantity'];
        }

        $externalEventId = "returns_v2:{$claimId}:{$returnStatus}:{$shipmentStatus}:{$statusMoney}";
        $idempotencyKey = hash('sha256', implode('|', [
            FinancialSourceEvent::SOURCE_ML_RETURNS_V2,
            (string) $account->id,
            (string) $order->order_id,
            $externalEventId,
        ]));

        $eventDate = $this->parseDate($payload['last_updated'] ?? $payload['date_created'] ?? null) ?? $observedAt;

        return [
            'meli_account_id' => $account->id,
            'meli_order_id' => $order->id,
            'order_id' => (string) $order->order_id,
            'pack_id' => $order->pack_id ? (string) $order->pack_id : null,
            'shipping_id' => $returnShippingId ?? $this->resolveShippingId($order),
            'claim_id' => $claimId,
            'payment_id' => null,
            'source' => FinancialSourceEvent::SOURCE_ML_RETURNS_V2,
            'external_event_id' => $externalEventId,
            'idempotency_key' => $idempotencyKey,
            'event_role' => FinancialSourceEvent::ROLE_INFORMATIVE,
            'event_category' => 'return_state',
            'movement_type' => 'RETURN_SNAPSHOT',
            'movement_subtype' => strtoupper($returnStatus),
            'amount_cents' => 0,
            'raw_amount_cents' => 0,
            'currency_id' => null,
            'currency_source' => null,
            'event_date' => $eventDate,
            'accounting_period' => $eventDate->format('Y-m'),
            'observed_at' => $observedAt,
            'reconciliation_status' => 'observed',
            'revision_number' => 1,
            'payload' => array_filter([
                'claim_id' => $claimId,
                'return_id' => isset($payload['id']) && is_scalar($payload['id']) ? (string) $payload['id'] : null,
                'return_status' => $returnStatus,
                'shipment_status' => $shipmentStatus !== '' ? $shipmentStatus : null,
                'status_money' => $statusMoney !== '' ? $statusMoney : null,
                'return_quantity' => $returnQuantity,
                'return_shipping_id' => $returnShippingId,
            ], static fn ($v) => $v !== null),
        ];
    }

    private function resolveShippingId(MeliOrder $order): ?string
    {
        if (filled($order->shipping_id)) {
            return trim((string) $order->shipping_id);
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $candidate = $raw['shipping']['id'] ?? null;

        return is_scalar($candidate) && trim((string) $candidate) !== '' ? trim((string) $candidate) : null;
    }

    /**
     * @return list<string>
     */
    private function extractClaimIds(MeliOrder $order): array
    {
        $ids = [];

        if ($order->relationLoaded('claims')) {
            foreach ($order->claims as $claim) {
                $cid = trim((string) ($claim->claim_id ?? ''));
                if ($cid !== '') {
                    $ids[$cid] = true;
                }
            }
        }

        $raw = is_array($order->raw) ? $order->raw : [];
        $mediations = is_array($raw['mediations'] ?? null) ? $raw['mediations'] : [];
        foreach ($mediations as $med) {
            $cid = is_array($med) ? trim((string) ($med['id'] ?? '')) : trim((string) $med);
            if ($cid !== '') {
                $ids[$cid] = true;
            }
        }

        return array_keys($ids);
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable) {
            return null;
        }
    }
}
