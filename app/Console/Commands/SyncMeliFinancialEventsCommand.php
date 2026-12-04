<?php

namespace App\Console\Commands;

use App\Services\Profitability\MeliFinancialEventSyncService;
use Illuminate\Console\Command;

class SyncMeliFinancialEventsCommand extends Command
{
    protected $signature = 'meli:sync-financial-events
        {--account= : ID de meli_accounts a sincronizar}
        {--order-id= : ID de orden de Mercado Libre específico}
        {--days=30 : Ventana de días hacia atrás (1-365)}
        {--max=20 : Máximo de órdenes a procesar en el lote (1-200)}
        {--delay-ms=250 : Pausa en milisegundos entre solicitudes HTTP (0-5000)}
        {--dry-run : Ejecuta sin escribir en BD ni renovar tokens OAuth}';

    protected $description = 'Sincroniza en lotes controlados los eventos financieros de Mercado Libre hacia el ledger local.';

    public function handle(MeliFinancialEventSyncService $syncService): int
    {
        $accountOpt = $this->option('account');
        $accountId = ($accountOpt !== null && $accountOpt !== '') ? (int) $accountOpt : null;
        $orderIdOpt = $this->option('order-id');
        $orderId = ($orderIdOpt !== null && trim((string) $orderIdOpt) !== '') ? trim((string) $orderIdOpt) : null;
        $days = (int) ($this->option('days') ?? 30);
        $max = (int) ($this->option('max') ?? 20);
        $delayMs = (int) ($this->option('delay-ms') ?? 250);
        $dryRun = (bool) $this->option('dry-run');

        if ($dryRun) {
            $this->info('[DRY-RUN] Modo simulación activo: sin escrituras en BD y sin renovación de tokens OAuth.');
        }

        $result = $syncService->sync([
            'account' => $accountId,
            'order_id' => $orderId,
            'days' => $days,
            'max' => $max,
            'delay_ms' => $delayMs,
            'dry_run' => $dryRun,
        ]);

        $this->table(
            ['Métrica', 'Valor'],
            [
                ['Estado', (string) ($result['status'] ?? 'unknown')],
                ['Dry-run', $dryRun ? 'Sí' : 'No'],
                ['Run ID', $result['run_id'] !== null ? (string) $result['run_id'] : 'N/A'],
                ['Órdenes seleccionadas', (string) ($result['orders_selected'] ?? 0)],
                ['Órdenes procesadas', (string) ($result['orders_processed'] ?? 0)],
                ['Eventos creados', (string) ($result['events_created'] ?? 0)],
                ['Eventos omitidos (idempotentes)', (string) ($result['events_skipped_idempotent'] ?? 0)],
                ['Vínculos de conciliación creados', (string) ($result['links_created'] ?? 0)],
                ['Solicitudes HTTP', (string) ($result['http_requests_count'] ?? 0)],
                ['Respuestas HTTP 206', (string) ($result['http_206_count'] ?? 0)],
                ['Respuestas HTTP 429', (string) ($result['http_429_count'] ?? 0)],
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
