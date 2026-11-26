<?php

namespace App\Services\Profitability;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Services\MercadoLibre\MeliAccountApiClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Throwable;

class MeliOrderShippingCostSyncService
{
    public const SOURCE_API_COSTS = 'api_costs';

    public const SOURCE_API_COSTS_ZERO = 'api_costs_zero';

    public const SOURCE_API_ERROR = 'api_error';

    public const SOURCE_SHIPMENT_PAYLOAD = 'shipment_payload';

    public const SOURCE_AGREED_DELIVERY = 'agreed_delivery';

    /** @var list<string> */
    public const CONFIRMED_SOURCES = [
        self::SOURCE_API_COSTS,
        self::SOURCE_API_COSTS_ZERO,
        self::SOURCE_AGREED_DELIVERY,
    ];

    public function __construct(
        private readonly MeliAccountApiClient $api,
    ) {}

    /**
     * Sincroniza de forma idempotente los costos reales de envío a cargo del vendedor
     * deduplicando por shipping_id para packs con múltiples órdenes.
     *
     * @return array{shipments_checked:int,orders_updated:int,confirmed:int,confirmed_zero:int,failed:int,skipped:int}
     */
    public function syncPending(
        ?int $accountId = null,
        int $days = 30,
        int $maxShipments = 50,
        int $delayMs = 250,
        bool $force = false,
        bool $dryRun = false,
    ): array {
        $summary = [
            'shipments_checked' => 0,
            'orders_updated' => 0,
            'confirmed' => 0,
            'confirmed_zero' => 0,
            'failed' => 0,
            'skipped' => 0,
        ];

        if (! Schema::hasTable('meli_orders') || ! Schema::hasColumn('meli_orders', 'seller_shipping_cost')) {
            return $summary;
        }

        $query = MeliOrder::query()
            ->whereNotNull('shipping_id')
            ->where('shipping_id', '!=', '')
            ->whereNotNull('meli_account_id')
            ->when($accountId !== null && $accountId > 0, fn ($q) => $q->where('meli_account_id', $accountId))
            ->when($days > 0, fn ($q) => $q->where('created_at', '>=', now()->subDays($days)->startOfDay()))
            ->where(function ($q): void {
                $q->whereNull('delivery_type')->orWhere('delivery_type', '!=', 'agreed_delivery');
            })
            ->where(function ($q): void {
                $q->whereNull('shipping_mode')->orWhere('shipping_mode', '!=', 'custom');
            });

        if (! $force) {
            $query->where(function ($q): void {
                $q->whereNull('seller_shipping_cost_source')
                    ->orWhereNotIn('seller_shipping_cost_source', self::CONFIRMED_SOURCES);
            });
        }

        $orders = $query
            ->orderByDesc('created_at')
            ->get([
                'id',
                'meli_account_id',
                'order_id',
                'shipping_id',
                'seller_shipping_cost',
                'seller_shipping_cost_source',
            ]);

        if ($orders->isEmpty()) {
            return $summary;
        }

        $groupedByShipment = $orders
            ->groupBy(fn (MeliOrder $order): string => ((int) $order->meli_account_id).':'.trim((string) $order->shipping_id))
            ->take(max(1, $maxShipments));

        $accounts = MeliAccount::query()
            ->whereIn('id', $orders->pluck('meli_account_id')->filter()->unique()->values()->all())
            ->whereNotNull('access_token')
            ->get()
            ->keyBy('id');

        $index = 0;
        foreach ($groupedByShipment as $groupOrders) {
            /** @var MeliOrder $first */
            $first = $groupOrders->first();
            $account = $accounts->get((int) $first->meli_account_id);
            $shippingId = trim((string) $first->shipping_id);

            if (! $account || $shippingId === '') {
                $summary['skipped']++;
                continue;
            }

            if ($index > 0 && $delayMs > 0) {
                Sleep::usleep($delayMs * 1000);
            }
            $index++;

            $summary['shipments_checked']++;

            if ($dryRun) {
                $summary['skipped']++;
                continue;
            }

            $outcome = $this->syncShipmentForOrders($account, $shippingId, $groupOrders->all());
            $summary['orders_updated'] += $outcome['orders_updated'];
            if ($outcome['status'] === 'confirmed') {
                $summary['confirmed']++;
            } elseif ($outcome['status'] === 'confirmed_zero') {
                $summary['confirmed_zero']++;
            } else {
                $summary['failed']++;
            }
        }

        return $summary;
    }

    /**
     * Consulta GET /shipments/{shippingId}/costs (solo lectura) y actualiza todas las órdenes
     * que comparten ese shipping_id sin sobrescribir jamás un dato financiero ya confirmado con error o cero.
     *
     * @param  list<MeliOrder>  $orders
     * @return array{status:string,cost:float|null,orders_updated:int}
     */
    public function syncShipmentForOrders(MeliAccount $account, string $shippingId, array $orders): array
    {
        $shippingId = trim($shippingId);
        if ($shippingId === '' || $orders === []) {
            return ['status' => 'failed', 'cost' => null, 'orders_updated' => 0];
        }

        try {
            $this->api->ensureFreshAccessToken($account);
            $response = $this->api->request(
                $account,
                'get',
                '/shipments/'.rawurlencode($shippingId).'/costs',
                [],
                refreshAfterUnauthorized: true,
                headers: ['X-Format-New' => 'true'],
                maxAttempts: 3,
            );

            $json = $response->json();
            $parsed = is_array($json) ? $this->extractSellerCost($json) : null;

            if ($parsed === null) {
                return $this->recordApiErrorSafely($orders, 'La respuesta de /shipments/{id}/costs no incluyó costo numérico del vendedor.');
            }

            $cost = round(max(0.0, $parsed), 2);
            $source = $cost > 0 ? self::SOURCE_API_COSTS : self::SOURCE_API_COSTS_ZERO;
            $now = now();
            $updated = 0;

            foreach ($orders as $order) {
                $order->forceFill([
                    'seller_shipping_cost' => $cost,
                    'seller_shipping_cost_source' => $source,
                    'seller_shipping_cost_synced_at' => $now,
                    'seller_shipping_cost_raw' => $json,
                ])->save();
                $updated++;
            }

            return [
                'status' => $cost > 0 ? 'confirmed' : 'confirmed_zero',
                'cost' => $cost,
                'orders_updated' => $updated,
            ];
        } catch (Throwable $e) {
            Log::warning('Error sincronizando costo de envío ML', [
                'meli_account_id' => $account->id,
                'shipping_id' => $shippingId,
                'error' => $this->api->sanitizeMessage($e->getMessage()),
            ]);

            return $this->recordApiErrorSafely($orders, $this->api->sanitizeMessage($e->getMessage()));
        }
    }

    /**
     * Extrae el costo real absorbido por el vendedor desde /shipments/{id}/costs.
     * Devuelve null si no hay dato numérico explícito (jamás convierte ausencia en 0).
     *
     * @param  array<string, mixed>  $json
     */
    public function extractSellerCost(array $json): ?float
    {
        foreach (['senders.0.cost', 'sender.cost'] as $key) {
            $value = data_get($json, $key);
            if (is_numeric($value)) {
                return round(max(0.0, (float) $value), 2);
            }
        }

        // Si senders es una lista, sumar costos de todos los senders que tengan cost numérico.
        $senders = $json['senders'] ?? null;
        if (is_array($senders) && $senders !== []) {
            $sum = 0.0;
            $foundNumeric = false;
            foreach ($senders as $sender) {
                if (is_array($sender) && isset($sender['cost']) && is_numeric($sender['cost'])) {
                    $sum += max(0.0, (float) $sender['cost']);
                    $foundNumeric = true;
                }
            }
            if ($foundNumeric) {
                return round($sum, 2);
            }
        }

        return null;
    }

    /**
     * Registra un fallo de API sin sobrescribir jamás un costo confirmado previo ni convertirlo en 0.00.
     *
     * @param  list<MeliOrder>  $orders
     * @return array{status:string,cost:float|null,orders_updated:int}
     */
    private function recordApiErrorSafely(array $orders, string $errorMessage): array
    {
        $updated = 0;

        foreach ($orders as $order) {
            $hasConfirmed = in_array((string) ($order->seller_shipping_cost_source ?? ''), self::CONFIRMED_SOURCES, true)
                && $order->seller_shipping_cost !== null;

            if ($hasConfirmed) {
                // Preservar el dato financiero válido ya confirmado.
                continue;
            }

            $order->forceFill([
                'seller_shipping_cost' => null,
                'seller_shipping_cost_source' => self::SOURCE_API_ERROR,
                'seller_shipping_cost_raw' => [
                    'error' => mb_substr($errorMessage, 0, 500),
                    'failed_at' => now()->toISOString(),
                ],
            ])->save();
            $updated++;
        }

        return [
            'status' => 'failed',
            'cost' => null,
            'orders_updated' => $updated,
        ];
    }
}
