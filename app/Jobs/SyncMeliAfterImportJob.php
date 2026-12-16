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

        try {
            if ($mode === 'disabled') {
                Log::info('SyncMeliAfterImportJob: sincronización post-importación deshabilitada por configuración.');
                $this->send('ℹ️ Importación terminada. La sincronización automática con ML está pausada por configuración.');

                return;
            }

            if ($mode === 'llantas_dry_run') {
                Artisan::call('llantas:meli-sync', ['--only-changed' => true, '--max' => 50]);
                $this->send('✅ Simulación (dry-run) de sincronización de llantas con Mercado Libre completada.');

                return;
            }

            if ($mode === 'llantas_apply') {
                Artisan::call('llantas:meli-discover', ['--mode' => 'recent', '--apply' => true, '--max' => 100]);
                Artisan::call('llantas:meli-sync', ['--apply' => true, '--only-changed' => true, '--max' => 100]);
                $this->send('✅ Sincronización independiente de llantas con Mercado Libre terminada (stock/precio).');

                return;
            }

            // Modo legacy por defecto para preservar comportamiento previo hasta autorización explícita de transición.
            Artisan::call('meli:sync-stock');

            $this->send("✅ Sincronización con Mercado Libre terminada (stock/precio).");
        } catch (\Throwable $e) {
            Log::error('❌ Error Sync ML', ['err' => $e->getMessage()]);
            $this->send("❌ Error sincronizando con ML: " . $e->getMessage());
            throw $e;
        }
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
