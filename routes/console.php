<?php

use App\Services\SyscomApiService;
use App\Support\MeliBeautyScheduledPriceSchedule;
use App\Support\SchedulerGlobalLock;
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
$globalLockEnabled = (bool) config('scheduler.global_serialization_lock', $recoveryMode);
$globalLockTtl = max(60, (int) config('scheduler.global_lock_ttl_seconds', 300));
$runStockSync = (bool) config('scheduler.tasks.stock_sync', ! $recoveryMode);
$runFullStockSync = (bool) config('scheduler.tasks.full_stock_sync', ! $recoveryMode);
$runHistoricalOrdersSync = (bool) config('scheduler.tasks.historical_orders_sync', ! $recoveryMode);
$runRecentOrdersRecovery = (bool) config('scheduler.tasks.recent_orders_recovery', true);
$runSyscomStockFast = (bool) config('scheduler.tasks.syscom_stock_fast', ! $recoveryMode);
$runPriceManagerSync = (bool) config('scheduler.tasks.price_manager_sync', ! $recoveryMode);
$runBeautyScheduledPrices = (bool) config('scheduler.tasks.beauty_scheduled_prices', ! $recoveryMode);
$runPhotoIndexReconcile = (bool) config('scheduler.tasks.photo_index_reconcile', ! $recoveryMode);
$syscomOrdersMax = max(1, (int) config('scheduler.syscom_orders_max', $recoveryMode ? 50 : 100));
$amsRefreshIntervalMinutes = (int) config('scheduler.ams_refresh_interval_minutes', 10);
$amsRefreshMax = max(1, (int) config('scheduler.ams_refresh_max', 150));
$runPendingShipmentsRefresh = (bool) config('scheduler.tasks.pending_shipments_refresh', true);
$pendingShipmentsIntervalMinutes = (int) config('scheduler.pending_shipments_interval_minutes', 10);
$pendingShipmentsMax = max(1, (int) config('scheduler.pending_shipments_max', 30));
$runLlantasMeliDiscover = (bool) config('scheduler.tasks.llantas_meli_discover', false);
$runLlantasMeliSync = (bool) config('scheduler.tasks.llantas_meli_sync', false);
$runLlantasMeliReconcile = (bool) config('scheduler.tasks.llantas_meli_reconcile', false);

$guardHeavy = static function ($event, string $taskName) use ($globalLockEnabled, $globalLockTtl) {
    if ($globalLockEnabled) {
        $event->when(static fn (): bool => SchedulerGlobalLock::acquire($taskName, $globalLockTtl))
            ->after(static function () use ($taskName): void {
                SchedulerGlobalLock::release($taskName);
            });
    }

    return $event;
};

// Refrescar tokens antes de expirar (cada 10 min) — ESENCIAL
$guardHeavy(
    Schedule::command('meli:refresh-token')
        ->everyTenMinutes()
        ->withoutOverlapping(15),
    'meli:refresh-token'
);

// Preguntas preventa de todas las cuentas vinculadas — ESENCIAL
$questionsEvent = $guardHeavy(
    Schedule::command('meli:sync-questions --pages=4')
        ->everyTwoMinutes()
        ->withoutOverlapping(10)
        ->appendOutputTo(storage_path('logs/meli-questions-sync.log')),
    'meli:sync-questions'
);
if ($allowBackground) {
    $questionsEvent->runInBackground();
}

// Reclamos abiertos — ESENCIAL
$claimsEvent = $guardHeavy(
    Schedule::command('meli:sync-claims --status=opened --days=0')
        ->everyFiveMinutes()
        ->withoutOverlapping(15)
        ->appendOutputTo(storage_path('logs/meli-claims-sync.log')),
    'meli:sync-claims'
);
if ($allowBackground) {
    $claimsEvent->runInBackground();
}

// Sincronizar inventario/precio local con Mercado Libre cada 15 minutos.
// Deshabilitado en modo recuperación operativa (escribe stock/precio en ML).
if ($runStockSync) {
    $guardHeavy(
        Schedule::command('meli:sync-stock')
            ->everyFifteenMinutes()
            ->withoutOverlapping(30),
        'meli:sync-stock'
    );
}

// Sincronizar catálogo e inventario de bodegas FULL de Mercado Libre.
// Deshabilitado en modo recuperación operativa (barrido pesado de inventario).
if ($runFullStockSync) {
    $fullStockEvent = $guardHeavy(
        Schedule::command('meli:sync-full-stock')
            ->twiceDaily(4, 14)
            ->withoutOverlapping(60)
            ->appendOutputTo(storage_path('logs/meli-full-stock-sync.log')),
        'meli:sync-full-stock'
    );
    if ($allowBackground) {
        $fullStockEvent->runInBackground();
    }
}

$meliSyncOrdersUserId = (int) config('services.meli.sync_orders_user_id');
if ($meliSyncOrdersUserId > 0) {
    // Pedidos del día comercial (America/Hermosillo) de todas las cuentas — ESENCIAL
    $guardHeavy(
        Schedule::command('meli:sync-orders --all-accounts --today')
            ->everyFiveMinutes()
            ->withoutOverlapping(15),
        'meli:sync-orders-today'
    );

    // Reconciliación incremental ligera ayer + hoy cada 30 min (cambios recientes + solapamiento)
    // Independiente de los barridos históricos de 14 y 60 días.
    if ($runRecentOrdersRecovery) {
        $guardHeavy(
            Schedule::command('meli:sync-orders --all-accounts --days=2 --recovery')
                ->everyThirtyMinutes()
                ->withoutOverlapping(25),
            'meli:sync-orders-recovery-2d'
        );
    }

    // Barridos históricos (14 y 60 días): deshabilitados en modo recuperación operativa
    // para evitar reprocesar históricos y saturar RAM/colas.
    if ($runHistoricalOrdersSync) {
        $guardHeavy(
            Schedule::command('meli:sync-orders --all-accounts --days=14')
                ->everyThirtyMinutes()
                ->withoutOverlapping(45),
            'meli:sync-orders-14d'
        );

        $guardHeavy(
            Schedule::command('meli:sync-orders --all-accounts --days=60')
                ->dailyAt('03:30')
                ->withoutOverlapping(120),
            'meli:sync-orders-60d'
        );
    }
}

// Stock y precios SYSCOM por lotes de hasta 300 IDs (independiente del inventario interno).
// En modo recuperación viene apagado por defecto y puede reactivarse con SCHEDULER_RUN_SYSCOM_STOCK_FAST=true.
if ($runSyscomStockFast) {
    $syscomStockFastEvent = $guardHeavy(
        Schedule::command('syscom:sync-stock-fast')
            ->hourlyAt(5)
            ->withoutOverlapping(55)
            ->appendOutputTo(storage_path('logs/syscom-stock-fast.log')),
        'syscom:sync-stock-fast'
    );
    if ($allowBackground) {
        $syscomStockFastEvent->runInBackground();
    }
}

// Convierte órdenes ML pagadas vigentes a pedidos SYSCOM (solo publicaciones SYSCOM-*) — ESENCIAL
$guardHeavy(
    Schedule::command("syscom:sync-orders-from-ml --max={$syscomOrdersMax}")
        ->everyTenMinutes()
        ->withoutOverlapping(15),
    'syscom:sync-orders-from-ml'
);

$guardHeavy(
    Schedule::command('syscom:cancel-orders-from-ml --max=50')
        ->everyTenMinutes()
        ->withoutOverlapping(15),
    'syscom:cancel-orders-from-ml'
);

// Mantiene alineado el listado AMS "Como ML · etiqueta lista" con el filtro real de ML — ESENCIAL
$amsRefreshEvent = Schedule::command("ams:refresh-ready-to-print --max={$amsRefreshMax}")
    ->withoutOverlapping(15);
match ($amsRefreshIntervalMinutes) {
    5 => $amsRefreshEvent->everyFiveMinutes(),
    15 => $amsRefreshEvent->everyFifteenMinutes(),
    30 => $amsRefreshEvent->everyThirtyMinutes(),
    default => $amsRefreshEvent->everyTenMinutes(),
};
$guardHeavy($amsRefreshEvent, 'ams:refresh-ready-to-print');

// Reconcilia envíos pendientes (pending/buffered y predespacho) para detectar liberación de etiquetas — R4.4.1
if ($runPendingShipmentsRefresh) {
    $pendingShipmentsEvent = Schedule::command("ams:refresh-pending-shipments --max={$pendingShipmentsMax}")
        ->withoutOverlapping(15);
    match ($pendingShipmentsIntervalMinutes) {
        5 => $pendingShipmentsEvent->everyFiveMinutes(),
        15 => $pendingShipmentsEvent->everyFifteenMinutes(),
        30 => $pendingShipmentsEvent->everyThirtyMinutes(),
        default => $pendingShipmentsEvent->everyTenMinutes(),
    };
    $guardHeavy($pendingShipmentsEvent, 'ams:refresh-pending-shipments');
}

// Heartbeat del panel de salud — ESENCIAL (ligero, fuera del lock global)
Schedule::command('system:heartbeat')
    ->everyMinute()
    ->withoutOverlapping(5);

if ($runBeautyScheduledPrices) {
    MeliBeautyScheduledPriceSchedule::register();
}

// Photo index reconciliation. Opt-in after the initial backfill.
// Advisory lock also protects against concurrent CLI rebuilds.
if ($runPhotoIndexReconcile && config('services.meli.photo_index_reconcile_enabled', false)) {
    $photoIndexEvent = $guardHeavy(
        Schedule::command('purchasing:sync-meli-photo-sku-index --incremental --scheduled --chunk=200')
            ->everyThirtyMinutes()
            ->withoutOverlapping(60)
            ->appendOutputTo(storage_path('logs/meli-photo-index-reconcile.log')),
        'purchasing:sync-meli-photo-sku-index'
    );
    if ($allowBackground) {
        $photoIndexEvent->runInBackground();
    }
}

// Meli-Price-Manager — deshabilitado en modo recuperación operativa
if ($runPriceManagerSync) {
    $guardHeavy(
        Schedule::command('meli-price-manager:sync-categories')
            ->dailyAt('03:10')
            ->withoutOverlapping(60)
            ->appendOutputTo(storage_path('logs/meli-price-manager-categories.log')),
        'meli-price-manager:sync-categories'
    );
}

// ===============================
// R4.5: Sincronizador exclusivo de llantas con Mercado Libre (deshabilitado por defecto)
// ===============================
if ($runLlantasMeliDiscover) {
    $discoverMax = max(1, (int) config('scheduler.llantas_meli_discover_max', 100));
    $discoverReq = max(10, (int) config('scheduler.llantas_meli_discover_max_requests', 80));
    $discoverSec = max(15, (int) config('scheduler.llantas_meli_discover_max_seconds', 90));

    // P1-04: Detección oportuna (< 5 min) priorizando publicaciones nuevas/recientes y pistas webhook.
    $guardHeavy(
        Schedule::command("llantas:meli-discover --mode=recent --apply --resume --max={$discoverMax} --max-requests={$discoverReq} --max-seconds={$discoverSec}")
            ->everyFiveMinutes()
            ->withoutOverlapping(15)
            ->appendOutputTo(storage_path('logs/llantas-meli-discover.log')),
        'llantas:meli-discover'
    );
}

if ($runLlantasMeliSync) {
    $syncMax = max(1, (int) config('scheduler.llantas_meli_sync_max', 50));
    $syncReq = max(10, (int) config('scheduler.llantas_meli_sync_max_requests', 80));
    $syncSec = max(15, (int) config('scheduler.llantas_meli_sync_max_seconds', 90));

    $guardHeavy(
        Schedule::command("llantas:meli-sync --apply --only-changed --resume --max={$syncMax} --max-requests={$syncReq} --max-seconds={$syncSec}")
            ->everyFifteenMinutes()
            ->withoutOverlapping(25)
            ->appendOutputTo(storage_path('logs/llantas-meli-sync.log')),
        'llantas:meli-sync'
    );
}

if ($runLlantasMeliReconcile) {
    $recMax = max(1, (int) config('scheduler.llantas_meli_reconcile_max', 100));
    $recReq = max(10, (int) config('scheduler.llantas_meli_reconcile_max_requests', 100));
    $recSec = max(15, (int) config('scheduler.llantas_meli_reconcile_max_seconds', 120));

    // Reconciliación completa acotada de catálogo (scan) cada hora.
    $guardHeavy(
        Schedule::command("llantas:meli-discover --mode=scan --apply --resume --max={$recMax} --max-requests={$recReq} --max-seconds={$recSec}")
            ->hourlyAt(20)
            ->withoutOverlapping(45)
            ->appendOutputTo(storage_path('logs/llantas-meli-reconcile.log')),
        'llantas:meli-reconcile-discover'
    );

    // P0-01: Reconciliación periódica acotada de discrepancias remotas aunque no haya cambios locales.
    $guardHeavy(
        Schedule::command("llantas:meli-sync --apply --resume --max={$recMax} --max-requests={$recReq} --max-seconds={$recSec}")
            ->hourlyAt(40)
            ->withoutOverlapping(45)
            ->appendOutputTo(storage_path('logs/llantas-meli-reconcile-sync.log')),
        'llantas:meli-reconcile-sync'
    );
}
