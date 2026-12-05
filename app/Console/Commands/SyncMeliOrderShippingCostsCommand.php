<?php

namespace App\Console\Commands;

use App\Services\Profitability\MeliOrderShippingCostSyncService;
use Illuminate\Console\Command;

class SyncMeliOrderShippingCostsCommand extends Command
{
    protected $signature = 'meli:sync-shipping-costs
                            {--account= : ID de cuenta meli_accounts}
                            {--days=30 : Días hacia atrás a revisar (0 = sin límite)}
                            {--max=50 : Máximo de envíos únicos (shipping_id) por ejecución}
                            {--delay-ms=250 : Pausa en milisegundos entre llamadas a la API}
                            {--force : Reconsultar incluso envíos ya confirmados}
                            {--dry-run : Simular sin llamar a la API ni escribir en BD}';

    protected $description = 'Sincroniza costos reales de envío a cargo del vendedor (/shipments/{id}/costs) de forma idempotente';

    public function handle(MeliOrderShippingCostSyncService $service): int
    {
        $accountId = $this->option('account') !== null && $this->option('account') !== ''
            ? (int) $this->option('account')
            : null;
        $days = max(0, (int) $this->option('days'));
        $max = max(1, (int) $this->option('max'));
        $delayMs = max(0, (int) $this->option('delay-ms'));
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');

        $result = $service->syncPending(
            accountId: $accountId,
            days: $days,
            maxShipments: $max,
            delayMs: $delayMs,
            force: $force,
            dryRun: $dryRun,
        );

        $this->info(sprintf(
            'Envíos revisados: %d | Órdenes actualizadas: %d | Confirmados (>0): %d | Cero confirmado: %d | Errores API: %d | Omitidos: %d',
            $result['shipments_checked'],
            $result['orders_updated'],
            $result['confirmed'],
            $result['confirmed_zero'],
            $result['failed'],
            $result['skipped'],
        ));

        return self::SUCCESS;
    }
}
