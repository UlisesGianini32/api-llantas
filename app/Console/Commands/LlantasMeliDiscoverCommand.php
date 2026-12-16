<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Llantas\Meli\TireMeliDiscoveryService;
use Illuminate\Console\Command;

class LlantasMeliDiscoverCommand extends Command
{
    protected $signature = 'llantas:meli-discover
                            {--apply : Aplica los vínculos en meli_publications y campo legacy MLM (por defecto es dry-run)}
                            {--account= : ID de meli_accounts o seller_id específico}
                            {--sku= : Uno o más SKUs separados por coma}
                            {--max=0 : Máximo de SKUs/ítems a procesar (0 = sin límite explícito, sujeto a presupuesto)}
                            {--max-requests=150 : Presupuesto máximo de intentos HTTP reales a Mercado Libre}
                            {--max-seconds=120 : Presupuesto máximo de tiempo en segundos}
                            {--mode=sku : Modo de descubrimiento: recent (publicaciones nuevas/recientes), sku (por catálogo de llantas) o scan (barrido completo)}
                            {--resume : Continuar desde el último checkpoint guardado}
                            {--reset-checkpoint : Reiniciar checkpoints (requiere --apply o --confirm-reset-checkpoint)}
                            {--confirm-reset-checkpoint : Confirmación explícita para reiniciar checkpoints sin --apply}
                            {--json : Emitir salida en formato JSON}';

    protected $description = 'Descubre y vincula publicaciones de llantas y compuestos en Mercado Libre sin modificar stock ni precio';

    public function handle(TireMeliDiscoveryService $service): int
    {
        $apply = (bool) $this->option('apply');
        $skuOption = trim((string) ($this->option('sku') ?? ''));
        $skus = $skuOption !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $skuOption))))
            : [];

        $result = $service->discover([
            'apply' => $apply,
            'account' => $this->option('account'),
            'skus' => $skus,
            'max' => max(0, (int) $this->option('max')),
            'max_requests' => max(1, (int) $this->option('max-requests')),
            'max_seconds' => max(5, (int) $this->option('max-seconds')),
            'mode' => (string) ($this->option('mode') ?? 'sku'),
            'resume' => (bool) $this->option('resume'),
            'reset_checkpoint' => (bool) $this->option('reset-checkpoint'),
            'confirm_reset_checkpoint' => (bool) $this->option('confirm-reset-checkpoint'),
        ]);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return ($result['ok'] ?? false) ? self::SUCCESS : self::FAILURE;
        }

        if (! ($result['ok'] ?? false)) {
            $this->warn((string) ($result['message'] ?? 'No se pudo completar el descubrimiento.'));

            return ($result['locked'] ?? false) ? self::SUCCESS : self::FAILURE;
        }

        $modeLabel = $apply ? 'APPLY' : 'DRY-RUN';
        $this->info(sprintf('llantas:meli-discover [%s | mode=%s]', $modeLabel, (string) $result['mode']));

        if (! empty($result['stopped_reason'])) {
            $this->warn('Corrida parcial detenida por: '.$result['stopped_reason'].' (sin marcar publicaciones como obsoletas).');
        }

        $stats = $result['stats'];
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Cuentas revisadas', $stats['accounts_checked']],
                ['SKUs consultados', $stats['skus_queried']],
                ['Publicaciones inspeccionadas', $stats['items_inspected']],
                ['Vínculos nuevos', $stats['linked_new']],
                ['Vínculos existentes', $stats['linked_existing']],
                ['Llantas individuales', $stats['matched_llantas']],
                ['Compuestos (par / juego4)', $stats['matched_compuestos']],
                ['Legacy MLM poblados', $stats['legacy_mlm_populated']],
                ['SKUs desconocidos (fuera de llantas)', $stats['unknown_sku']],
                ['SKUs ambiguos', $stats['ambiguous_sku']],
                ['Publicaciones sin SKU', $stats['missing_sku']],
                ['Conflictos de SKU / variaciones', $stats['sku_conflicts']],
                ['Seller mismatch', $stats['seller_mismatch']],
                ['Conflictos de cuenta', $stats['account_conflicts']],
                ['HTTP 429 (rate limit)', $stats['rate_limited']],
                ['Errores auth (401/403)', $stats['auth_errors']],
                ['Errores servidor (5xx)', $stats['server_errors']],
                ['Otros errores', $stats['errors']],
                ['Peticiones HTTP usadas', $stats['requests_used']],
                ['Tiempo (s)', $stats['elapsed_seconds']],
            ],
        );

        if (! empty($result['issues'])) {
            $this->warn(sprintf('Se registraron %d hallazgos (muestra):', count($result['issues'])));
            foreach (array_slice($result['issues'], 0, 15) as $issue) {
                $this->line(sprintf(
                    '  [%s] account=%s mlm=%s sku=%s -> %s',
                    (string) $issue['type'],
                    (string) $issue['account_id'],
                    (string) ($issue['mlm'] ?? '-'),
                    (string) ($issue['sku'] ?? '-'),
                    (string) $issue['message'],
                ));
            }
        }

        return self::SUCCESS;
    }
}
