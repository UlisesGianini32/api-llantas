<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncMeliAfterImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800; // 30 min
    public int $tries = 1;

    public function __construct(public string $chatId) {}

    public function handle(): void
    {
        $mode = strtolower(trim((string) config('services.meli.telegram_import_sync_mode', 'legacy')));
        $applyAuthorized = (bool) config('services.meli.telegram_import_sync_apply_authorized', false);

        try {
            if ($mode === 'disabled') {
                Log::info('SyncMeliAfterImportJob: sincronización post-importación deshabilitada por configuración.');
                $this->send('ℹ️ Importación terminada. La sincronización automática con ML está pausada por configuración.');

                return;
            }

            if ($mode === 'llantas_dry_run') {
                $exitCode = Artisan::call('llantas:meli-sync', [
                    '--only-changed' => true,
                    '--max' => 50,
                    '--json' => true,
                ]);
                $parsed = $this->parseJsonOutput(Artisan::output());
                $problem = $this->detectExecutionProblem($exitCode, $parsed);
                if ($problem !== null) {
                    Log::warning('SyncMeliAfterImportJob: simulación llantas_dry_run con incidencias', ['problem' => $problem]);
                    $this->send("⚠️ Simulación (dry-run) de llantas finalizó con incidencias: {$problem}");

                    return;
                }

                $this->send('✅ Simulación (dry-run) de sincronización de llantas con Mercado Libre completada sin errores.');

                return;
            }

            if ($mode === 'llantas_apply') {
                if (! $applyAuthorized) {
                    Log::warning('SyncMeliAfterImportJob: llantas_apply bloqueado por falta de autorización operativa.');
                    $this->send('⚠️ Sincronización llantas_apply bloqueada: requiere autorización operativa explícita (MELI_TELEGRAM_IMPORT_SYNC_APPLY_AUTHORIZED=true).');

                    return;
                }

                $discoverCode = Artisan::call('llantas:meli-discover', [
                    '--mode' => 'recent',
                    '--apply' => true,
                    '--max' => 100,
                    '--json' => true,
                ]);
                $discoverProblem = $this->detectExecutionProblem($discoverCode, $this->parseJsonOutput(Artisan::output()));
                if ($discoverProblem !== null) {
                    Log::warning('SyncMeliAfterImportJob: descubrimiento con incidencias', ['problem' => $discoverProblem]);
                    $this->send("⚠️ Descubrimiento de llantas incompleto o con errores: {$discoverProblem}. No se ejecutó sincronización.");

                    return;
                }

                $syncCode = Artisan::call('llantas:meli-sync', [
                    '--apply' => true,
                    '--only-changed' => true,
                    '--max' => 100,
                    '--json' => true,
                ]);
                $syncProblem = $this->detectExecutionProblem($syncCode, $this->parseJsonOutput(Artisan::output()));
                if ($syncProblem !== null) {
                    Log::warning('SyncMeliAfterImportJob: sincronización llantas con incidencias', ['problem' => $syncProblem]);
                    $this->send("⚠️ Sincronización de llantas finalizó con incidencias: {$syncProblem}");

                    return;
                }

                $this->send('✅ Sincronización independiente de llantas con Mercado Libre terminada (stock/precio).');

                return;
            }

            // Modo legacy por defecto para preservar comportamiento previo hasta autorización explícita de transición.
            $exitCode = Artisan::call('meli:sync-stock');
            if ($exitCode !== 0) {
                Log::error('SyncMeliAfterImportJob: meli:sync-stock devolvió código de salida distinto de 0', ['exit_code' => $exitCode]);
                $this->send("❌ La sincronización con Mercado Libre terminó con error (exit={$exitCode}).");

                return;
            }

            $this->send('✅ Sincronización con Mercado Libre terminada (stock/precio).');
        } catch (\Throwable $e) {
            Log::error('❌ Error Sync ML', ['err' => $e->getMessage()]);
            $this->send('❌ Error sincronizando con ML: '.$e->getMessage());
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseJsonOutput(string $output): ?array
    {
        $decoded = json_decode(trim($output), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Evalúa código de salida, locks, cortes parciales y contadores de error antes de reportar éxito.
     *
     * @param  array<string, mixed>|null  $payload
     */
    private function detectExecutionProblem(int $exitCode, ?array $payload): ?string
    {
        if ($exitCode !== 0) {
            return "exit_code={$exitCode}";
        }

        if ($payload === null) {
            return 'salida JSON no interpretable';
        }

        if (($payload['locked'] ?? false) === true) {
            return 'lock activo por otra ejecución';
        }

        if (($payload['ok'] ?? false) !== true) {
            return (string) ($payload['message'] ?? 'ejecución fallida');
        }

        if (($payload['partial_run'] ?? false) === true || ! empty($payload['stopped_reason'])) {
            return 'corrida parcial ('.(string) ($payload['stopped_reason'] ?? 'presupuesto').')';
        }

        $stats = is_array($payload['stats'] ?? null) ? $payload['stats'] : [];
        foreach (['auth_errors', 'rate_limited', 'server_errors', 'failed', 'errors', 'unverified_puts', 'skipped_locked'] as $metric) {
            if (((int) ($stats[$metric] ?? 0)) > 0) {
                return "{$metric}=".(int) $stats[$metric];
            }
        }

        return null;
    }

    private function send(string $text): void
    {
        $token = (string) env('TELEGRAM_BOT_TOKEN');

        Http::timeout(20)->post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $this->chatId,
            'text'    => $text,
        ]);
    }
}
