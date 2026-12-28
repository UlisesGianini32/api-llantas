<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Llantas\Meli\TireMeliSyncService;
use Illuminate\Console\Command;

class LlantasMeliSyncCommand extends Command
{
    protected $signature = 'llantas:meli-sync
                            {--apply : Aplica los cambios vía PUT en Mercado Libre (por defecto es dry-run)}
                            {--account= : ID de meli_accounts o seller_id específico}
                            {--sku= : Uno o más SKUs separados por coma}
                            {--mlm= : Uno o más IDs MLM separados por coma}
                            {--only-changed : Solo evaluar publicaciones pendientes o con cambios locales desde la última confirmación}
                            {--max=50 : Máximo de publicaciones a evaluar en esta corrida}
                            {--max-requests=120 : Presupuesto máximo de intentos HTTP reales a Mercado Libre}
                            {--max-seconds=120 : Presupuesto máximo de tiempo en segundos}
                            {--resume : Continuar desde el último checkpoint guardado por cuenta}
                            {--reset-checkpoint : Reiniciar checkpoints (requiere --apply o --confirm-reset-checkpoint)}
                            {--confirm-reset-checkpoint : Confirmación explícita para reiniciar checkpoints sin --apply}
                            {--json : Emitir salida en formato JSON}';

    protected $description = 'Sincroniza stock y precio exclusivamente de llantas y compuestos con Mercado Libre';

    public function handle(TireMeliSyncService $service): int
    {
        $apply = (bool) $this->option('apply');
        $skuOption = trim((string) ($this->option('sku') ?? ''));
        $skus = $skuOption !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $skuOption))))
            : [];

        $mlmOption = trim((string) ($this->option('mlm') ?? ''));
        $mlms = $mlmOption !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $mlmOption))))
            : [];

        $result = $service->sync([
            'apply' => $apply,
            'account' => $this->option('account'),
            'skus' => $skus,
            'mlms' => $mlms,
            'only_changed' => (bool) $this->option('only-changed'),
            'max' => max(0, (int) $this->option('max')),
            'max_requests' => max(1, (int) $this->option('max-requests')),
            'max_seconds' => max(5, (int) $this->option('max-seconds')),
            'resume' => (bool) $this->option('resume'),
            'reset_checkpoint' => (bool) $this->option('reset-checkpoint'),
            'confirm_reset_checkpoint' => (bool) $this->option('confirm-reset-checkpoint'),
        ]);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return ($result['ok'] ?? false) ? self::SUCCESS : self::FAILURE;
        }

        if (! ($result['ok'] ?? false)) {
            $this->warn((string) ($result['message'] ?? 'No se pudo completar la sincronización.'));

            return ($result['locked'] ?? false) ? self::SUCCESS : self::FAILURE;
        }

        $modeLabel = $apply ? 'APPLY' : 'DRY-RUN';
        $this->info(sprintf('llantas:meli-sync [%s | outcome=%s]', $modeLabel, (string) ($result['outcome'] ?? 'success')));

        if (! empty($result['stopped_reason'])) {
            $this->warn('Corrida parcial detenida por: '.$result['stopped_reason']);
        }

        $stats = $result['stats'];
        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Cuentas revisadas', $stats['accounts_checked']],
                ['Publicaciones evaluadas', $stats['evaluated']],
                ['Actualizaciones planificadas (dry-run)', $stats['would_update']],
                ['Actualizaciones aplicadas (PUT)', $stats['updated']],
                ['Omitidas sin cambios (no-op)', $stats['skipped_noop']],
                ['Omitidas sin cambio local (--only-changed)', $stats['skipped_unchanged']],
                ['Omitidas por estado no editable', $stats['skipped_status']],
                ['Omitidas por variaciones', $stats['skipped_variations']],
                ['Omitidas por ambigüedad / conflicto SKU', $stats['skipped_ambiguous']],
                ['Omitidas por seller_mismatch', $stats['skipped_seller_mismatch']],
                ['Omitidas por precio inválido', $stats['skipped_invalid_price']],
                ['Omitidas por lock concurrente', $stats['skipped_locked']],
                ['Stock protegido (FULL)', $stats['full_stock_protected']],
                ['Stock protegido (multialmacén)', $stats['multi_warehouse_protected']],
                ['Stock protegido (Inventory ownership)', $stats['inventory_owned_stock_protected']],
                ['Fallbacks endpoint obsoleto', $stats['deprecated_endpoint_fallbacks'] ?? 0],
                ['HTTP 429 (rate limit)', $stats['rate_limited']],
                ['Errores auth (401/403)', $stats['auth_errors']],
                ['Errores servidor (5xx)', $stats['server_errors']],
                ['Fallos PUT (4xx)', $stats['failed']],
                ['Peticiones HTTP usadas', $stats['requests_used']],
                ['Tiempo (s)', $stats['elapsed_seconds']],
            ],
        );

        if (! empty($result['actions'])) {
            $this->line(sprintf('Acciones (%d muestra):', count($result['actions'])));
            foreach (array_slice($result['actions'], 0, 15) as $action) {
                $this->line(sprintf(
                    '  [%s] account=%s mlm=%s sku=%s payload=%s',
                    $action['applied'] ? 'APPLIED' : 'PLANNED',
                    (string) $action['account_id'],
                    (string) $action['mlm'],
                    (string) $action['sku'],
                    (string) json_encode($action['payload'], JSON_UNESCAPED_UNICODE),
                ));
            }
        }

        if (! empty($result['issues'])) {
            $this->warn(sprintf('Hallazgos (%d muestra):', count($result['issues'])));
            foreach (array_slice($result['issues'], 0, 15) as $issue) {
                $this->line(sprintf(
                    '  [%s] account=%s mlm=%s sku=%s endpoint=%s -> %s',
                    (string) $issue['type'],
                    (string) $issue['account_id'],
                    (string) ($issue['mlm'] ?? '-'),
                    (string) ($issue['sku'] ?? '-'),
                    (string) ($issue['endpoint'] ?? '-'),
                    (string) $issue['message'],
                ));
            }
        }

        return self::SUCCESS;
    }
}
