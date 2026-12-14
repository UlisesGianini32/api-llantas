<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\MercadoLibre\MeliHistoricalShipmentReconciliationService;
use Illuminate\Console\Command;

/**
 * PASO 5.9.2-B / 5.9.2-B.1 — Comando acotado de reconciliación logística histórica de envíos ML.
 *
 * - Usa exclusivamente el token vigente vía getReadOnly() (0 renovaciones OAuth en dry-run y real).
 * - Exclusión mutua en store seguro fuera de BD (file/array), compatible con CACHE_STORE=database.
 * - Filtros acumulativos (--account, --channel, --from, --to, --order-ids) y --only-target-status.
 * - Actualización exclusiva de campos logísticos sin observadores ni efectos secundarios.
 */
class ReconcileHistoricalShipmentStatusesCommand extends Command
{
    protected $signature = 'meli:reconcile-historical-shipments
                            {--account= : ID de cuenta Mercado Libre específica (meli_accounts.id)}
                            {--channel=all : Canal comercial: all, syscom o llantas}
                            {--from= : Fecha inicial YYYY-MM-DD (zona horaria contable America/Hermosillo)}
                            {--to= : Fecha final YYYY-MM-DD (zona horaria contable America/Hermosillo)}
                            {--order-ids= : Lista separada por comas de order_ids de Mercado Libre}
                            {--max=50 : Tope máximo de envíos únicos (cuenta + shipping_id) a procesar}
                            {--max-http=50 : Presupuesto máximo de solicitudes HTTP a Mercado Libre}
                            {--delay-ms=250 : Pausa en milisegundos entre solicitudes HTTP}
                            {--only-target-status= : Si se indica (ej. delivered), solo actualiza órdenes cuyo estado remoto coincida}
                            {--dry-run : Consulta y compara sin escrituras en BD ni renovación automática de tokens}
                            {--json : Emite el resultado completo en formato JSON}';

    protected $description = 'Reconcilia de forma acotada estados logísticos históricos de envíos Mercado Libre sin efectos secundarios.';

    public function handle(MeliHistoricalShipmentReconciliationService $service): int
    {
        $asJson = (bool) $this->option('json');
        $dryRun = (bool) $this->option('dry-run');

        if (! $asJson) {
            $modeLabel = $dryRun ? 'DRY-RUN (0 escrituras BD, 0 refresh OAuth)' : 'EJECUCIÓN REAL (solo campos logísticos, 0 refresh OAuth)';
            $this->info("=== Reconciliación histórica de envíos ML [{$modeLabel}] ===");
        }

        $onProgress = $asJson
            ? null
            : function (array $item): void {
                $idx = (int) ($item['progress_index'] ?? 0);
                $total = (int) ($item['progress_total'] ?? 0);
                $acc = (int) ($item['account_id'] ?? 0);
                $orderId = (string) ($item['order_id'] ?? '');
                $shipId = (string) ($item['shipping_id'] ?? '');
                $localSt = (string) ($item['local_status'] ?? 'null');
                $remoteSt = (string) ($item['remote_status'] ?? 'null');
                $action = strtoupper((string) ($item['action'] ?? ''));
                $reason = (string) ($item['reason'] ?? '');

                $line = sprintf(
                    '[%d/%d] cuenta=#%d order=%s shipping=%s | %s -> %s | %s (%s)',
                    $idx,
                    $total,
                    $acc,
                    $orderId,
                    $shipId,
                    $localSt,
                    $remoteSt,
                    $action,
                    $reason
                );

                if (str_starts_with((string) ($item['action'] ?? ''), 'skipped_')) {
                    $this->warn($line);
                } else {
                    $this->line($line);
                }
            };

        $result = $service->reconcile([
            'account_id' => $this->option('account'),
            'channel' => $this->option('channel'),
            'from' => $this->option('from'),
            'to' => $this->option('to'),
            'order_ids' => $this->option('order-ids'),
            'max' => $this->option('max'),
            'max_http' => $this->option('max-http'),
            'delay_ms' => $this->option('delay-ms'),
            'only_target_status' => $this->option('only-target-status'),
            'dry_run' => $dryRun,
        ], $onProgress);

        if ($asJson) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->newLine();
            $this->info(sprintf(
                'Estado=%s%s | órdenes=%d | envíos_dedup=%d | consultados=%d | http=%d | %s=%d | sin_cambios=%d | omitidos_antiguos=%d | omitidos_target=%d | omitidos_json=%d | duración=%d ms',
                (string) $result['status'],
                ! empty($result['partial']) ? ' [PARCIAL]' : '',
                (int) $result['orders_selected'],
                (int) $result['shipments_deduplicated'],
                (int) $result['shipments_consulted'],
                (int) $result['http_requests'],
                $dryRun ? 'actualizaría' : 'actualizados',
                $dryRun ? (int) $result['orders_would_update'] : (int) $result['orders_updated'],
                (int) $result['orders_unchanged'],
                (int) $result['orders_skipped_stale_or_ambiguous'],
                (int) ($result['orders_skipped_target_status_mismatch'] ?? 0),
                (int) ($result['orders_skipped_serialization_error'] ?? 0),
                (int) $result['duration_ms'],
            ));

            if (! empty($result['halt_reason'])) {
                $this->warn('Motivo de interrupción/parcialidad: '.(string) $result['halt_reason']);
            }

            if (! empty($result['transitions'])) {
                $this->line('Transiciones: '.json_encode($result['transitions'], JSON_UNESCAPED_UNICODE));
            }

            if (! empty($result['orders_missing_or_out_of_scope'])) {
                $this->warn('Órdenes solicitadas no encontradas o fuera de alcance/filtros: '.implode(', ', $result['orders_missing_or_out_of_scope']));
            }

            if (! empty($result['cache_invalidated_account_ids'])) {
                $this->info('Caché de Rentabilidad invalidada (acotada) para cuenta(s): '.implode(', ', $result['cache_invalidated_account_ids']));
            }

            if (! empty($result['error'])) {
                $this->error('Detalle: '.(string) $result['error']);
            }
        }

        return $result['status'] === MeliHistoricalShipmentReconciliationService::STATUS_COMPLETED
            ? self::SUCCESS
            : self::FAILURE;
    }
}
