<?php

namespace App\Console\Commands;

use App\Models\AutomotiveBranch;
use App\Models\AutomotiveMeliPublication;
use App\Models\MeliAccount;
use App\Models\User;
use App\Services\Autopartes\Meli\AutomotiveMeliPublishService;
use Illuminate\Console\Command;

/**
 * PASO 4.8: Comando Artisan de diagnóstico y reconciliación de publicaciones Autopartes ML.
 * Opera en modo --dry-run por defecto; requiere --apply explícito para modificar estado.
 */
class ReconcileAutopartesMeliCommand extends Command
{
    protected $signature = 'autopartes:meli-reconcile
        {--branch=HMO : Código de sucursal de Autopartes}
        {--limit=5 : Lote máximo por ejecución (1..5)}
        {--apply : Ejecutar reconciliación real (sin esta bandera corre en dry-run)}';

    protected $description = 'Diagnostica y reconcilia publicaciones ambiguas (unknown_result / reconciliation_required) de Autopartes Mercado Libre (dry-run por defecto).';

    public function handle(AutomotiveMeliPublishService $publishService): int
    {
        $branchCode = strtoupper(trim((string) $this->option('branch')));
        $limit = max(1, min(5, (int) $this->option('limit')));
        $apply = (bool) $this->option('apply');

        $branch = AutomotiveBranch::query()->where('code', $branchCode)->first();
        if (! $branch) {
            $this->error("Sucursal [{$branchCode}] no encontrada.");

            return self::FAILURE;
        }

        $pending = AutomotiveMeliPublication::query()
            ->where('branch_id', $branch->getKey())
            ->whereIn('local_status', [
                AutomotiveMeliPublication::STATUS_UNKNOWN_RESULT,
                AutomotiveMeliPublication::STATUS_RECONCILIATION_REQUIRED,
            ])
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $this->info(($apply ? '[APPLY] ' : '[DRY-RUN] ').'Publicaciones pendientes de reconciliación en '.$branchCode.': '.$pending->count());

        foreach ($pending as $pub) {
            $this->line("- ID={$pub->id} SKU={$pub->stable_sku} status={$pub->local_status} account={$pub->meli_account_id}");
            if (! $apply) {
                continue;
            }
            $account = MeliAccount::query()->find($pub->meli_account_id);
            $actor = $pub->created_by ? User::query()->find($pub->created_by) : null;
            if (! $account || ! $actor) {
                $this->warn("  Omitida publicación {$pub->id}: cuenta o usuario responsable no disponible.");

                continue;
            }
            $updated = $publishService->reconcilePublication($branch, $pub, $account, $actor);
            $this->info("  Reconciliada -> status={$updated->local_status} mlm_id=".($updated->mlm_id ?? 'null'));
        }

        return self::SUCCESS;
    }
}
