<?php

$recoveryMode = filter_var(env('SCHEDULER_OPERATIONAL_RECOVERY_MODE', false), FILTER_VALIDATE_BOOL);

return [
    /*
    |--------------------------------------------------------------------------
    | Modo de recuperación operativa del scheduler (R4.3)
    |--------------------------------------------------------------------------
    |
    | Cuando SCHEDULER_OPERATIONAL_RECOVERY_MODE=true, solo se programan las
    | tareas esenciales de operación (tokens, preguntas, reclamos, pedidos del
    | día de ambas cuentas, etiquetas AMS, pedidos/cancelaciones SYSCOM y
    | heartbeat), deshabilitando barridos históricos y escrituras automáticas
    | de stock o precios hacia Mercado Libre para evitar acumulación de jobs y
    | saturación de RAM en servidores con recursos acotados.
    |
    */
    'operational_recovery_mode' => $recoveryMode,

    /*
    |--------------------------------------------------------------------------
    | Toggles granulares por grupo de tareas
    |--------------------------------------------------------------------------
    |
    | Por defecto se habilitan en operación normal y se deshabilitan cuando
    | operational_recovery_mode=true. Pueden sobrescribirse individualmente
    | por variable de entorno para reactivación progresiva controlada.
    |
    */
    'tasks' => [
        'stock_sync' => filter_var(
            env('SCHEDULER_RUN_STOCK_SYNC', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        'full_stock_sync' => filter_var(
            env('SCHEDULER_RUN_FULL_STOCK_SYNC', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        'historical_orders_sync' => filter_var(
            env('SCHEDULER_RUN_HISTORICAL_ORDERS_SYNC', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        // Reconciliación incremental ligera ayer + hoy cada 30 min (independiente de barridos históricos 14/60d).
        'recent_orders_recovery' => filter_var(
            env('SCHEDULER_RUN_RECENT_ORDERS_RECOVERY', true),
            FILTER_VALIDATE_BOOL
        ),
        // Reconciliación de envíos pendientes (pending/buffered y predespacho) cada 10 min (R4.4.1).
        'pending_shipments_refresh' => filter_var(
            env('SCHEDULER_RUN_PENDING_SHIPMENTS_REFRESH', true),
            FILTER_VALIDATE_BOOL
        ),
        'syscom_stock_fast' => filter_var(
            env('SCHEDULER_RUN_SYSCOM_STOCK_FAST', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        'price_manager_sync' => filter_var(
            env('SCHEDULER_RUN_PRICE_MANAGER_SYNC', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        'beauty_scheduled_prices' => filter_var(
            env('SCHEDULER_RUN_BEAUTY_SCHEDULED_PRICES', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        'photo_index_reconcile' => filter_var(
            env('SCHEDULER_RUN_PHOTO_INDEX_RECONCILE', ! $recoveryMode),
            FILTER_VALIDATE_BOOL
        ),
        // R4.5: Sincronizador exclusivo e independiente de llantas (deshabilitados por defecto hasta autorización).
        'llantas_meli_discover' => filter_var(
            env('SCHEDULER_RUN_LLANTAS_MELI_DISCOVER', false),
            FILTER_VALIDATE_BOOL
        ),
        'llantas_meli_sync' => filter_var(
            env('SCHEDULER_RUN_LLANTAS_MELI_SYNC', false),
            FILTER_VALIDATE_BOOL
        ),
        'llantas_meli_reconcile' => filter_var(
            env('SCHEDULER_RUN_LLANTAS_MELI_RECONCILE', false),
            FILTER_VALIDATE_BOOL
        ),
    ],

    // En modo recuperación evitamos runInBackground() para no lanzar múltiples procesos PHP concurrentes en 1.6 GiB RAM.
    'allow_background_processes' => filter_var(
        env('SCHEDULER_ALLOW_BACKGROUND_PROCESSES', ! $recoveryMode),
        FILTER_VALIDATE_BOOL
    ),

    // Exclusión mutua global entre tareas pesadas distintas desde invocaciones paralelas de cron (R4.3.1).
    'global_serialization_lock' => filter_var(
        env('SCHEDULER_GLOBAL_SERIALIZATION_LOCK', $recoveryMode),
        FILTER_VALIDATE_BOOL
    ),
    'global_lock_key' => (string) env('SCHEDULER_GLOBAL_LOCK_KEY', 'scheduler:r43:heavy-task-lock'),
    'global_lock_ttl_seconds' => max(60, (int) env('SCHEDULER_GLOBAL_LOCK_TTL_SECONDS', 300)),

    // Lote máximo para syscom:sync-orders-from-ml desde el scheduler (más acotado en recuperación).
    'syscom_orders_max' => max(1, (int) env('SCHEDULER_SYSCOM_ORDERS_MAX', $recoveryMode ? 50 : 100)),

    // Frecuencia y lote de ams:refresh-ready-to-print (valores permitidos: 5, 10, 15, 30 minutos).
    'ams_refresh_interval_minutes' => in_array((int) env('SCHEDULER_AMS_REFRESH_INTERVAL_MINUTES', 10), [5, 10, 15, 30], true)
        ? (int) env('SCHEDULER_AMS_REFRESH_INTERVAL_MINUTES', 10)
        : 10,
    'ams_refresh_max' => max(1, min(500, (int) env('SCHEDULER_AMS_REFRESH_MAX', 150))),

    // Frecuencia y presupuesto de ams:refresh-pending-shipments (R4.4.1).
    'pending_shipments_interval_minutes' => in_array((int) env('SCHEDULER_PENDING_SHIPMENTS_INTERVAL_MINUTES', 10), [5, 10, 15, 30], true)
        ? (int) env('SCHEDULER_PENDING_SHIPMENTS_INTERVAL_MINUTES', 10)
        : 10,
    'pending_shipments_max' => max(1, min(150, (int) env('SCHEDULER_PENDING_SHIPMENTS_MAX', 30))),
    'pending_shipments_max_http_requests' => max(1, min(300, (int) env('SCHEDULER_PENDING_SHIPMENTS_MAX_HTTP_REQUESTS', 60))),
    'pending_shipments_max_seconds' => max(15, min(150, (int) env('SCHEDULER_PENDING_SHIPMENTS_MAX_SECONDS', 90))),

    // Presupuestos y límites de memoria para el sincronizador independiente de llantas (R4.5).
    'llantas_meli_discover_max' => max(1, min(500, (int) env('SCHEDULER_LLANTAS_MELI_DISCOVER_MAX', 100))),
    'llantas_meli_discover_max_requests' => max(10, min(500, (int) env('SCHEDULER_LLANTAS_MELI_DISCOVER_MAX_REQUESTS', 80))),
    'llantas_meli_discover_max_seconds' => max(15, min(240, (int) env('SCHEDULER_LLANTAS_MELI_DISCOVER_MAX_SECONDS', 90))),

    'llantas_meli_sync_max' => max(1, min(500, (int) env('SCHEDULER_LLANTAS_MELI_SYNC_MAX', 50))),
    'llantas_meli_sync_max_requests' => max(10, min(500, (int) env('SCHEDULER_LLANTAS_MELI_SYNC_MAX_REQUESTS', 80))),
    'llantas_meli_sync_max_seconds' => max(15, min(240, (int) env('SCHEDULER_LLANTAS_MELI_SYNC_MAX_SECONDS', 90))),

    'llantas_meli_reconcile_max' => max(1, min(500, (int) env('SCHEDULER_LLANTAS_MELI_RECONCILE_MAX', 100))),
    'llantas_meli_reconcile_max_requests' => max(10, min(500, (int) env('SCHEDULER_LLANTAS_MELI_RECONCILE_MAX_REQUESTS', 100))),
    'llantas_meli_reconcile_max_seconds' => max(15, min(240, (int) env('SCHEDULER_LLANTAS_MELI_RECONCILE_MAX_SECONDS', 120))),

    'llantas_meli_memory_limit_mb' => max(64, min(1024, (int) env('SCHEDULER_LLANTAS_MELI_MEMORY_LIMIT_MB', 256))),
];
