<?php

namespace App\Console\Commands;

use App\Services\Profitability\MeliFinancialEventSyncService;
use Illuminate\Console\Command;

class SyncMeliFinancialEventsCommand extends Command
{
    protected $signature = 'meli:sync-financial-events
        {--account= : ID de meli_accounts a sincronizar}
        {--order-id= : ID de orden de Mercado Libre específico}
        {--mode= : Modo de sincronización: batch (default), individual o period}
        {--batch-size=10 : Cantidad de órdenes por solicitud agrupada a Billing (1-60)}
        {--channel=all : Filtro de canal: all, syscom o llantas}
        {--period= : Mes contable de órdenes a seleccionar (YYYY-MM)}
        {--from= : Fecha inicial de órdenes (YYYY-MM-DD)}
        {--to= : Fecha final de órdenes (YYYY-MM-DD)}
        {--reconciliation-status=all : Estado de conciliación: all, pending, partial o pending_or_partial}
        {--period-key= : Clave de periodo ML para endpoint de periodo (ej. 2026-11-01)}
        {--document-types=BILL,CREDIT_NOTE : Tipos de documento para modo period (BILL,CREDIT_NOTE)}
        {--period-limit=100 : Tamaño de página en modo period (1-1000)}
        {--resume-run= : ID de financial_sync_runs para reanudar desde su checkpoint}
        {--skip-shipping-costs : Evitar llamadas a /shipments/{id}/costs}
        {--days=30 : Ventana de días hacia atrás cuando no se indica period/from/to (1-365)}
        {--max=20 : Máximo de órdenes a procesar en el lote (1-500)}
        {--delay-ms=250 : Pausa en milisegundos entre solicitudes HTTP (0-15000)}
        {--max-http= : Presupuesto máximo de solicitudes HTTP en la corrida (1-600)}
        {--dry-run : Ejecuta sin escribir en BD ni renovar tokens OAuth}';

    protected $description = 'Sincroniza en lotes agrupados o por periodo los eventos financieros de Mercado Libre hacia el ledger local.';

    public function handle(MeliFinancialEventSyncService $syncService): int
    {
        $accountOpt = $this->option('account');
        $accountId = ($accountOpt !== null && $accountOpt !== '') ? (int) $accountOpt : null;
        $orderIdOpt = $this->option('order-id');
        $orderId = ($orderIdOpt !== null && trim((string) $orderIdOpt) !== '') ? trim((string) $orderIdOpt) : null;
        $modeOpt = $this->option('mode');
        $mode = ($modeOpt !== null && trim((string) $modeOpt) !== '') ? trim((string) $modeOpt) : null;
        $batchSize = (int) ($this->option('batch-size') ?? MeliFinancialEventSyncService::DEFAULT_BATCH_SIZE);
        $channel = (string) ($this->option('channel') ?? 'all');
        $periodOpt = $this->option('period');
        $period = ($periodOpt !== null && trim((string) $periodOpt) !== '') ? trim((string) $periodOpt) : null;
        $fromOpt = $this->option('from');
        $from = ($fromOpt !== null && trim((string) $fromOpt) !== '') ? trim((string) $fromOpt) : null;
        $toOpt = $this->option('to');
        $to = ($toOpt !== null && trim((string) $toOpt) !== '') ? trim((string) $toOpt) : null;
        $reconciliationStatus = (string) ($this->option('reconciliation-status') ?? 'all');
        $periodKeyOpt = $this->option('period-key');
        $periodKey = ($periodKeyOpt !== null && trim((string) $periodKeyOpt) !== '') ? trim((string) $periodKeyOpt) : null;
        $documentTypesOpt = (string) ($this->option('document-types') ?? 'BILL,CREDIT_NOTE');
        $documentTypes = array_values(array_filter(array_map('trim', explode(',', $documentTypesOpt)), static fn (string $v) => $v !== ''));
        $periodLimit = (int) ($this->option('period-limit') ?? MeliFinancialEventSyncService::DEFAULT_PERIOD_LIMIT);
        $resumeRunOpt = $this->option('resume-run');
        $resumeRunId = ($resumeRunOpt !== null && $resumeRunOpt !== '') ? (int) $resumeRunOpt : null;
        $skipShippingCosts = (bool) $this->option('skip-shipping-costs');
        $days = (int) ($this->option('days') ?? 30);
        $max = (int) ($this->option('max') ?? 20);
        $delayMs = (int) ($this->option('delay-ms') ?? 250);
        $maxHttpOpt = $this->option('max-http');
        $maxHttpRequests = ($maxHttpOpt !== null && $maxHttpOpt !== '') ? (int) $maxHttpOpt : null;
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info('[DRY-RUN] Modo simulación activo: sin escrituras en BD y sin renovación de tokens OAuth.');
        }

        $payload = [
            'account' => $accountId,
            'order_id' => $orderId,
            'batch_size' => $batchSize,
            'channel' => $channel,
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'reconciliation_status' => $reconciliationStatus,
            'period_key' => $periodKey,
            'document_types' => $documentTypes,
            'period_limit' => $periodLimit,
            'resume_run_id' => $resumeRunId,
            'skip_shipping_costs' => $skipShippingCosts,
            'days' => $days,
            'max' => $max,
            'delay_ms' => $delayMs,
            'max_http_requests' => $maxHttpRequests,
            'dry_run' => $dryRun,
        ];
        if ($mode !== null) {
            $payload['mode'] = $mode;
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

        if (($result['status'] ?? '') === 'locked') {
            $this->warn((string) ($result['message'] ?? 'Sincronización bloqueada por otra corrida activa.'));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
