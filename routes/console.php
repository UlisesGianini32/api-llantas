<?php

use App\Services\SyscomApiService;
use App\Support\MeliBeautyScheduledPriceSchedule;
use App\Support\SyscomCarritoPagoHelper;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('syscom:order-pago-methods', function (SyscomApiService $api) {
    try {
        $token = $api->getAccessToken();
    } catch (\Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }

    $baseUrl = rtrim((string) config('services.syscom.base_url', 'https://developers.syscom.mx/api/v1'), '/');
    $resp = Http::withToken($token)->acceptJson()->timeout(30)->get($baseUrl.'/carrito/pago');

    if (! $resp->successful()) {
        $this->error('SYSCOM /carrito/pago: '.$resp->status().' '.$resp->body());

        return 1;
    }

    $flat = SyscomCarritoPagoHelper::flattenPaymentMethods($resp->json());

    if ($flat === []) {
        $this->warn('Sin métodos en la respuesta.');

        return 0;
    }

    $this->info('SYSCOM pago: metodo_pago = ID forma.pue (generar) | codigo_sat = Forma de pago en PDF');
    $this->newLine();

    foreach ($flat as $row) {
        $nombre = (string) ($row['nombre'] ?? '');
        $titulo = (string) ($row['titulo'] ?? '');
        $codigo = (string) ($row['codigo_sat'] ?? '');
        $pue = (string) ($row['metodo_pago_pue'] ?? '');
        $ppd = (string) ($row['metodo_pago_ppd'] ?? '');

        $parts = array_filter([
            $nombre !== '' ? $nombre : null,
            $titulo !== '' ? "({$titulo})" : null,
            $codigo !== '' ? "codigo_sat={$codigo}" : null,
            $pue !== '' ? "metodo_pago_si_pue={$pue}" : null,
            $ppd !== '' ? "metodo_pago_si_ppd={$ppd}" : null,
        ]);
        $this->line('  '.implode(' | ', $parts));
    }

    $tipoPago = (string) config('syscom.orders_from_meli.tipo_pago', 'pue');
    $prefer = (string) config('syscom.orders_from_meli.metodo_pago_prefer', 'tarjeta+credito');
    $resolved = SyscomCarritoPagoHelper::resolvePaymentForOrder($resp->json(), $tipoPago, $prefer);
    $this->newLine();
    $this->info(sprintf(
        'Selección tarjeta crédito: metodo_pago=%s | codigo_sat=%s | %s',
        $resolved['metodo_pago'] !== '' ? $resolved['metodo_pago'] : '(vacío)',
        $resolved['codigo_sat'] ?? '—',
        $resolved['label'] !== '' ? $resolved['label'] : 'sin coincidencia'
    ));
    if (($resolved['source'] ?? '') !== '') {
        $this->line('  origen: '.$resolved['source']);
    }
    $this->comment('Tarjeta crédito en sucursal → SYSCOM_ORDER_METODO_PAGO_ID=04 (codigo_sat cuando no hay forma.pue).');
    $this->comment('«CONDICIONADO A PAGO» = pedido OK; SYSCOM espera confirmar cobro en portal/cartera.');

    return 0;
})->purpose('Lista métodos de pago SYSCOM (GET /carrito/pago)');

// ===============================
// ✅ SCHEDULE (Laravel 12)
// ===============================

$recoveryMode = (bool) config('scheduler.operational_recovery_mode', false);
$allowBackground = (bool) config('scheduler.allow_background_processes', ! $recoveryMode);
$runStockSync = (bool) config('scheduler.tasks.stock_sync', ! $recoveryMode);
$runFullStockSync = (bool) config('scheduler.tasks.full_stock_sync', ! $recoveryMode);
$runHistoricalOrdersSync = (bool) config('scheduler.tasks.historical_orders_sync', ! $recoveryMode);
$runSyscomStockFast = (bool) config('scheduler.tasks.syscom_stock_fast', ! $recoveryMode);
$runPriceManagerSync = (bool) config('scheduler.tasks.price_manager_sync', ! $recoveryMode);
$runBeautyScheduledPrices = (bool) config('scheduler.tasks.beauty_scheduled_prices', ! $recoveryMode);
$runPhotoIndexReconcile = (bool) config('scheduler.tasks.photo_index_reconcile', ! $recoveryMode);
$syscomOrdersMax = max(1, (int) config('scheduler.syscom_orders_max', $recoveryMode ? 50 : 100));

// Refrescar tokens antes de expirar (cada 10 min) — ESENCIAL
Schedule::command('meli:refresh-token')
    ->everyTenMinutes()
    ->withoutOverlapping(15);

// Preguntas preventa de todas las cuentas vinculadas — ESENCIAL
$questionsEvent = Schedule::command('meli:sync-questions --pages=4')
    ->everyTwoMinutes()
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/meli-questions-sync.log'));
if ($allowBackground) {
    $questionsEvent->runInBackground();
}

// Reclamos abiertos — ESENCIAL
$claimsEvent = Schedule::command('meli:sync-claims --status=opened --days=0')
    ->everyFiveMinutes()
    ->withoutOverlapping(15)
    ->appendOutputTo(storage_path('logs/meli-claims-sync.log'));
if ($allowBackground) {
    $claimsEvent->runInBackground();
}

// Sincronizar inventario/precio local con Mercado Libre cada 15 minutos.
// Deshabilitado en modo recuperación operativa (escribe stock/precio en ML).
if ($runStockSync) {
    Schedule::command('meli:sync-stock')
        ->everyFifteenMinutes()
        ->withoutOverlapping(30);
}

// Sincronizar catálogo e inventario de bodegas FULL de Mercado Libre.
// Deshabilitado en modo recuperación operativa (barrido pesado de inventario).
if ($runFullStockSync) {
    $fullStockEvent = Schedule::command('meli:sync-full-stock')
        ->twiceDaily(4, 14)
        ->withoutOverlapping(60)
        ->appendOutputTo(storage_path('logs/meli-full-stock-sync.log'));
    if ($allowBackground) {
        $fullStockEvent->runInBackground();
    }
}

$meliSyncOrdersUserId = (int) config('services.meli.sync_orders_user_id');
if ($meliSyncOrdersUserId > 0) {
    // Pedidos del día de todas las cuentas — ESENCIAL
    Schedule::command('meli:sync-orders --all-accounts --today')
        ->everyFiveMinutes()
        ->withoutOverlapping(15);

    // Barridos históricos (14 y 60 días): deshabilitados en modo recuperación operativa
    // para evitar reprocesar históricos y saturar RAM/colas.
    if ($runHistoricalOrdersSync) {
        Schedule::command('meli:sync-orders --all-accounts --days=14')
            ->everyThirtyMinutes()
            ->withoutOverlapping(45);

        Schedule::command('meli:sync-orders --all-accounts --days=60')
            ->dailyAt('03:30')
            ->withoutOverlapping(120);
    }
}

// Stock y precios SYSCOM por lotes de hasta 300 IDs.
// Deshabilitado en modo recuperación operativa (escribe stock/precio en ML).
if ($runSyscomStockFast) {
    $syscomStockFastEvent = Schedule::command('syscom:sync-stock-fast')
        ->hourlyAt(5)
        ->withoutOverlapping(55)
        ->appendOutputTo(storage_path('logs/syscom-stock-fast.log'));
    if ($allowBackground) {
        $syscomStockFastEvent->runInBackground();
    }
}

// Convierte órdenes ML pagadas vigentes a pedidos SYSCOM (solo publicaciones SYSCOM-*) — ESENCIAL
Schedule::command("syscom:sync-orders-from-ml --max={$syscomOrdersMax}")
    ->everyTenMinutes()
    ->withoutOverlapping(15);

Schedule::command('syscom:cancel-orders-from-ml --max=50')
    ->everyTenMinutes()
    ->withoutOverlapping(15);

// Mantiene alineado el listado AMS "Como ML · etiqueta lista" con el filtro real de ML — ESENCIAL
Schedule::command('ams:refresh-ready-to-print --max=300')
    ->everyTenMinutes()
    ->withoutOverlapping(15);

// Heartbeat del panel de salud — ESENCIAL
Schedule::command('system:heartbeat')
    ->everyMinute()
    ->withoutOverlapping(5);

if ($runBeautyScheduledPrices) {
    MeliBeautyScheduledPriceSchedule::register();
}

// Photo index reconciliation. Opt-in after the initial backfill.
// Advisory lock also protects against concurrent CLI rebuilds.
if ($runPhotoIndexReconcile && config('services.meli.photo_index_reconcile_enabled', false)) {
    $photoIndexEvent = Schedule::command('purchasing:sync-meli-photo-sku-index --incremental --scheduled --chunk=200')
        ->everyThirtyMinutes()
        ->withoutOverlapping(60)
        ->appendOutputTo(storage_path('logs/meli-photo-index-reconcile.log'));
    if ($allowBackground) {
        $photoIndexEvent->runInBackground();
    }
}

// Meli-Price-Manager — deshabilitado en modo recuperación operativa
if ($runPriceManagerSync) {
    Schedule::command('meli-price-manager:sync-categories')
        ->dailyAt('03:10')
        ->withoutOverlapping(60)
        ->appendOutputTo(storage_path('logs/meli-price-manager-categories.log'));
}
