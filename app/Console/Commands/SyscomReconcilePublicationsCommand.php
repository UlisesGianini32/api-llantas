<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Syscom\SyscomPublicationSyncService;
use Illuminate\Console\Command;

class SyscomReconcilePublicationsCommand extends Command
{
    protected $signature = 'syscom:reconcile-publications
                            {--dry-run : Modo diagnóstico explícito sin escribir en BD ni en Mercado Libre (comportamiento por defecto)}
                            {--sku= : Uno o más SKUs SYSCOM separados por coma (ej. SYSCOM-183737)}
                            {--mlm= : Uno o más IDs MLM separados por coma}
                            {--account= : ID local de meli_accounts, seller_id remoto, o "unassigned"}
                            {--limit=100 : Máximo de publicaciones a inspeccionar}
                            {--after-id=0 : Cursor determinista (procesar solo meli_publications.id > after-id)}
                            {--max-puts=50 : Máximo de PUT permitidos en Mercado Libre por ejecución (--apply-meli)}
                            {--only-stale : Solo publicaciones sin fecha de sincronización o con antigüedad >= 7 días}
                            {--only-zero-stock : Solo publicaciones cuyo producto SYSCOM tiene stock_hermosillo = 0}
                            {--only-pending : Solo publicaciones marcadas con syscom_sync_pending_at}
                            {--delay-ms=0 : Pausa en milisegundos entre lotes HTTP para control de tasa}
                            {--max-requests=100 : Presupuesto máximo de peticiones HTTP a Mercado Libre}
                            {--apply-local : Escritura explícita SOLO en BD local (estado, sub_status, raw, last_sync_at y meli_account_id tras verificar seller_id remoto)}
                            {--apply-meli : Escritura explícita en BD local y Mercado Libre (PUT solo en publicaciones elegibles, nunca moderadas)}
                            {--json : Emitir salida completa en formato JSON}';

    protected $description = 'Audita y reconcilia de forma segura publicaciones SYSCOM en Mercado Libre por cuenta y MLM (modo diagnóstico por defecto)';

    public function handle(SyscomPublicationSyncService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $applyLocal = (bool) $this->option('apply-local');
        $applyMeli = (bool) $this->option('apply-meli');

        if ($dryRun && ($applyLocal || $applyMeli)) {
            $this->error('Conflicto de opciones: --dry-run no puede combinarse con --apply-local ni --apply-meli.');

            return self::INVALID;
        }

        $skuRaw = trim((string) ($this->option('sku') ?? ''));
        $skus = $skuRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $skuRaw))))
            : [];

        $mlmRaw = trim((string) ($this->option('mlm') ?? ''));
        $mlms = $mlmRaw !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $mlmRaw))))
            : [];

        $result = $service->reconcile([
            'apply_local' => $applyLocal,
            'apply_meli' => $applyMeli,
            'skus' => $skus,
            'mlms' => $mlms,
            'account' => $this->option('account') ? trim((string) $this->option('account')) : null,
            'limit' => max(1, (int) ($this->option('limit') ?: 100)),
            'after_id' => max(0, (int) ($this->option('after-id') ?: 0)),
            'max_puts' => max(1, (int) ($this->option('max-puts') ?: 50)),
            'only_stale' => (bool) $this->option('only-stale'),
            'only_zero_stock' => (bool) $this->option('only-zero-stock'),
            'only_pending' => (bool) $this->option('only-pending'),
            'delay_ms' => max(0, (int) ($this->option('delay-ms') ?: 0)),
            'max_requests' => max(1, (int) ($this->option('max-requests') ?: 100)),
        ]);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return ($result['ok'] ?? false) ? self::SUCCESS : self::FAILURE;
        }

        $mode = strtoupper((string) ($result['mode'] ?? 'dry-run'));
        $this->info("syscom:reconcile-publications [{$mode}]");

        if (! empty($result['message'])) {
            $this->line((string) $result['message']);
        }

        $stats = $result['stats'] ?? [];
        if (! empty($stats['stopped_reason'])) {
            $this->warn('Ejecución detenida anticipadamente por: '.$stats['stopped_reason']);
        }

        $this->table(
            ['Métrica', 'Cantidad'],
            [
                ['Publicaciones evaluadas', $stats['evaluated'] ?? 0],
                ['Consultadas remotamente OK', $stats['remote_fetched'] ?? 0],
                ['Sin cuenta asignada (meli_account_id NULL)', $stats['unassigned_account'] ?? 0],
                ['Propietario remoto verificado (match meli_accounts)', $stats['account_verified_match'] ?? 0],
                ['Vendedor remoto distinto al esperado (seller_mismatch)', $stats['seller_mismatch'] ?? 0],
                ['Vendedor remoto sin cuenta local (owner_unmatched)', $stats['owner_unmatched'] ?? 0],
                ['Publicaciones moderadas / restringidas', $stats['moderated'] ?? 0],
                ['Activas remotamente con stock_hermosillo = 0', $stats['active_zero_stock'] ?? 0],
                ['Diferencia de estado (local vs remoto)', $stats['status_drift'] ?? 0],
                ['Diferencia de cantidad (local vs remoto)', $stats['qty_drift'] ?? 0],
                ['Publicaciones obsoletas (stale)', $stats['stale'] ?? 0],
                ['SKUs con sobreexposición compartida', $stats['shared_sku_overexposure'] ?? 0],
                ['Candidatos a reconciliación local', $stats['local_reconcile_candidates'] ?? 0],
                ['Actualizadas localmente', $stats['local_updated'] ?? 0],
                ['Candidatos a actualización ML (PUT)', $stats['meli_update_candidates'] ?? 0],
                ['Actualizadas en Mercado Libre (PUT)', $stats['meli_updated'] ?? 0],
                ['Protegidas por moderación (sin PUT)', $stats['meli_skipped_moderated'] ?? 0],
                ['Protegidas por seller/cuenta (sin PUT)', $stats['meli_skipped_seller_mismatch'] ?? 0],
                ['Protegidas por Inventory ownership', $stats['meli_skipped_inventory_owned'] ?? 0],
                ['Errores HTTP / Fallos PUT', ($stats['http_errors'] ?? 0).' / '.($stats['meli_failed'] ?? 0)],
                ['HTTP 429 (rate limit)', $stats['rate_limited_429'] ?? 0],
                ['Peticiones HTTP usadas', $stats['requests_used'] ?? 0],
                ['Último ID procesado (usar con --after-id=)', $result['last_processed_id'] ?? 0],
            ],
        );

        $rows = (array) ($result['rows'] ?? []);
        if ($rows !== []) {
            $this->line(sprintf('Detalle (%d muestra):', min(30, count($rows))));
            $tableRows = [];
            foreach (array_slice($rows, 0, 30) as $r) {
                $tableRows[] = [
                    $r['mlm'],
                    $r['sku'],
                    ($r['local_account_id'] ?? 'NULL').' / '.($r['remote_seller_id'] ?? '—'),
                    ($r['local_status'] ?: '—').' → '.($r['remote_status'] ?: '—'),
                    ($r['local_qty'] ?? '—').' / '.($r['remote_qty'] ?? '—').' (HMO:'.($r['syscom_stock_hermosillo'] ?? '—').')',
                    implode(',', (array) ($r['flags'] ?? [])),
                    $r['local_action'].' | '.$r['meli_action'],
                ];
            }
            $this->table(
                ['MLM', 'SKU', 'Cuenta / Seller', 'Estado L→R', 'Qty L/R (HMO)', 'Banderas', 'Acciones'],
                $tableRows,
            );
        }

        $issues = (array) ($result['issues'] ?? []);
        if ($issues !== []) {
            $this->warn(sprintf('Incidencias detectadas (%d):', count($issues)));
            foreach (array_slice($issues, 0, 20) as $issue) {
                $this->line(sprintf(
                    '  [%s] mlm=%s sku=%s -> %s',
                    (string) ($issue['type'] ?? 'issue'),
                    (string) ($issue['mlm'] ?? '-'),
                    (string) ($issue['sku'] ?? '-'),
                    (string) ($issue['message'] ?? ''),
                ));
            }
        }

        return ($result['ok'] ?? false) ? self::SUCCESS : self::FAILURE;
    }
}
