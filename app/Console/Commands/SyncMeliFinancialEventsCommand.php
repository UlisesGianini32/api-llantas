<?php

namespace App\Console\Commands;

use App\Services\Profitability\MeliFinancialEventSyncService;
use Illuminate\Console\Command;

class SyncMeliFinancialEventsCommand extends Command
{
    public const EXIT_PARTIAL_OR_ERRORS = 2;

    public const EXIT_RATE_LIMITED = 3;

    public const EXIT_BUDGET_REACHED = 4;

    public const EXIT_LOCKED = 5;

    public const EXIT_INVALID_OPTIONS = 6;

    public const EXIT_SCHEMA_MISSING = 7;

    protected $signature = 'meli:sync-financial-events
        {--account= : ID de meli_accounts a sincronizar}
        {--order-id= : ID de orden de Mercado Libre específico}
        {--mode= : Modo de sincronización: batch (default), individual o period}
        {--batch-size= : Cantidad de órdenes por solicitud agrupada a Billing (1-60; default 10)}
        {--channel= : Filtro de canal: all, syscom o llantas (default all)}
        {--period= : Mes contable de órdenes a seleccionar (YYYY-MM)}
        {--from= : Fecha inicial de órdenes (YYYY-MM-DD)}
        {--to= : Fecha final de órdenes (YYYY-MM-DD)}
        {--reconciliation-status= : Estado de conciliación: all, pending, partial o pending_or_partial (default all)}
        {--period-key= : Clave de periodo ML para endpoint de periodo (ej. 2026-11-01)}
        {--document-types= : Tipos de documento para modo period (default BILL,CREDIT_NOTE)}
        {--period-limit= : Tamaño de página en modo period (1-1000; default 100)}
        {--resume-run= : ID de financial_sync_runs para reanudar desde su checkpoint}
        {--skip-shipping-costs : Evitar llamadas a /shipments/{id}/costs}
        {--days= : Ventana de días hacia atrás cuando no se indica period/from/to (1-365; default 30)}
        {--max= : Máximo de órdenes a procesar en el lote (1-500; default 20)}
        {--delay-ms= : Pausa en milisegundos entre solicitudes HTTP (0-15000; default 250)}
        {--max-http= : Presupuesto máximo de solicitudes HTTP en la corrida (1-600)}
        {--dry-run : Ejecuta sin escribir en BD ni renovar tokens OAuth}';

    protected $description = 'Sincroniza en lotes agrupados o por periodo los eventos financieros de Mercado Libre hacia el ledger local.';

    public function handle(MeliFinancialEventSyncService $syncService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if ($dryRun) {
            $this->info('[DRY-RUN] Modo simulación activo: sin escrituras en BD y sin renovación de tokens OAuth.');
        }

        // P0-02: enviar ÚNICAMENTE opciones proporcionadas explícitamente para no sobrescribir
        // la configuración persistida al utilizar --resume-run.
        $payload = ['dry_run' => $dryRun];

        if (($val = $this->option('resume-run')) !== null && $val !== '') {
            $payload['resume_run_id'] = (int) $val;
        }
        if (($val = $this->option('account')) !== null && $val !== '') {
            $payload['account'] = (int) $val;
        }
        if (($val = $this->option('order-id')) !== null && trim((string) $val) !== '') {
            $payload['order_id'] = trim((string) $val);
        }
        if (($val = $this->option('mode')) !== null && trim((string) $val) !== '') {
            $payload['mode'] = trim((string) $val);
        }
        if (($val = $this->option('batch-size')) !== null && $val !== '') {
            $payload['batch_size'] = (int) $val;
        }
        if (($val = $this->option('channel')) !== null && trim((string) $val) !== '') {
            $payload['channel'] = trim((string) $val);
        }
        if (($val = $this->option('period')) !== null && trim((string) $val) !== '') {
            $payload['period'] = trim((string) $val);
        }
        if (($val = $this->option('from')) !== null && trim((string) $val) !== '') {
            $payload['from'] = trim((string) $val);
        }
        if (($val = $this->option('to')) !== null && trim((string) $val) !== '') {
            $payload['to'] = trim((string) $val);
        }
        if (($val = $this->option('reconciliation-status')) !== null && trim((string) $val) !== '') {
            $payload['reconciliation_status'] = trim((string) $val);
        }
        if (($val = $this->option('period-key')) !== null && trim((string) $val) !== '') {
            $payload['period_key'] = trim((string) $val);
        }
        if (($val = $this->option('document-types')) !== null && trim((string) $val) !== '') {
            $payload['document_types'] = array_values(array_filter(
                array_map('trim', explode(',', (string) $val)),
                static fn (string $v) => $v !== '',
            ));
        }
        if (($val = $this->option('period-limit')) !== null && $val !== '') {
            $payload['period_limit'] = (int) $val;
        }
        if ((bool) $this->option('skip-shipping-costs')) {
            $payload['skip_shipping_costs'] = true;
        }
        if (($val = $this->option('days')) !== null && $val !== '') {
            $payload['days'] = (int) $val;
        }
        if (($val = $this->option('max')) !== null && $val !== '') {
            $payload['max'] = (int) $val;
        }
        if (($val = $this->option('delay-ms')) !== null && $val !== '') {
            $payload['delay_ms'] = (int) $val;
        }
        if (($val = $this->option('max-http')) !== null && $val !== '') {
            $payload['max_http_requests'] = (int) $val;
        }

        $result = $syncService->sync($payload);

        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Estado', (string) ($result['status'] ?? 'unknown')],
                ['Modo', (string) ($result['mode'] ?? 'batch')],
                ['Dry-run', $dryRun ? 'Sí' : 'No'],
                ['Run ID', $result['run_id'] !== null ? (string) $result['run_id'] : 'N/A'],
                ['Órdenes seleccionadas', (string) ($result['orders_selected'] ?? 0)],
                ['Órdenes procesadas', (string) ($result['orders_processed'] ?? 0)],
                ['Excluidas (impuestos ambiguos)', (string) ($result['orders_excluded_ambiguous_tax'] ?? 0)],
                ['Lotes Billing solicitados', (string) ($result['batches_requested'] ?? 0)],
                ['Páginas de periodo', (string) ($result['period_pages_fetched'] ?? 0)],
                ['Eventos creados', (string) ($result['events_created'] ?? 0)],
                ['Eventos omitidos (idempotentes)', (string) ($result['events_skipped_idempotent'] ?? 0)],
                ['Vínculos de conciliación creados', (string) ($result['links_created'] ?? 0)],
                ['Solicitudes HTTP', (string) ($result['http_requests_count'] ?? 0)],
                ['shipping_costs omitidos', (string) ($result['shipping_costs_skipped'] ?? 0)],
                ['Respuestas HTTP 206', (string) ($result['http_206_count'] ?? 0)],
                ['Respuestas HTTP 429 / encapsulado', (string) ($result['http_429_count'] ?? 0)],
                ['Retry-After (s)', $result['retry_after_seconds'] !== null ? (string) $result['retry_after_seconds'] : 'N/A'],
                ['Errores', (string) ($result['errors_count'] ?? 0)],
            ]
        );

        foreach (($result['notes'] ?? []) as $note) {
            $this->warn((string) $note);
        }

        $status = (string) ($result['status'] ?? 'unknown');
        if ($status !== 'completed' && ! empty($result['message'])) {
            $this->warn((string) $result['message']);
        }

        return match ($status) {
            'completed' => self::SUCCESS,
            'partial', 'completed_with_errors' => self::EXIT_PARTIAL_OR_ERRORS,
            'rate_limited' => self::EXIT_RATE_LIMITED,
            'budget_reached' => self::EXIT_BUDGET_REACHED,
            'locked' => self::EXIT_LOCKED,
            'invalid_options' => self::EXIT_INVALID_OPTIONS,
            'schema_missing' => self::EXIT_SCHEMA_MISSING,
            default => self::FAILURE,
        };
    }
}
