<?php

namespace App\Console\Commands;

use App\Services\Autopartes\Meli\AutomotiveMeliOrderRecoveryService;
use Illuminate\Console\Command;

/**
 * P0-07: Conciliación acotada de pedidos HMO fallidos (dry-run por defecto).
 */
class AutopartesMeliRecoverOrdersCommand extends Command
{
    protected $signature = 'autopartes:meli-recover-orders {--limit=20} {--apply : Ejecutar recuperación real contra ML}';

    protected $description = 'Inspecciona o recupera pedidos fallidos de Autopartes HMO en Mercado Libre (dry-run por defecto).';

    public function handle(AutomotiveMeliOrderRecoveryService $recovery): int
    {
        $limit = max(1, min((int) $this->option('limit'), 50));
        $dryRun = ! (bool) $this->option('apply');

        $summary = $recovery->reconcilePendingFailures($limit, $dryRun);
        $this->line(json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return self::SUCCESS;
    }
}
