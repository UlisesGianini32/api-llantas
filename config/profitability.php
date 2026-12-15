<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Controles efectivos de despliegue inicial limitado (PASO 5.3)
    |--------------------------------------------------------------------------
    | Todas las acciones financieras oficiales, importaciones productivas de
    | Mercado Pago y reingresos físicos permanecen deshabilitados por defecto
    | en backend (incluso para administradores) hasta autorización explícita.
    */
    'official_settlements_enabled' => (bool) env('PROFITABILITY_OFFICIAL_SETTLEMENTS_ENABLED', false),

    'mp_import_enabled' => (bool) env('PROFITABILITY_MP_IMPORT_ENABLED', false),

    'return_restock_enabled' => (bool) env('PROFITABILITY_RETURN_RESTOCK_ENABLED', false),

    'tax_repair_enabled' => (bool) env('PROFITABILITY_TAX_REPAIR_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Zona horaria contable para cortes de cierres mensuales (YYYY-MM)
    |--------------------------------------------------------------------------
    */
    'accounting_timezone' => (string) env('PROFITABILITY_ACCOUNTING_TIMEZONE', 'America/Hermosillo'),

    /*
    |--------------------------------------------------------------------------
    | Caché acotada de métricas financieras (P0 rendimiento)
    |--------------------------------------------------------------------------
    | Por defecto usa el store 'file' en producción cuando CACHE_STORE=database
    | para mantener GET /rentabilidad-comisiones estrictamente con 0 escrituras BD.
    */
    'summary_cache_enabled' => filter_var(env('PROFITABILITY_SUMMARY_CACHE_ENABLED', true), FILTER_VALIDATE_BOOL),
    'summary_cache_store' => env('PROFITABILITY_SUMMARY_CACHE_STORE', null),
    'summary_cache_ttl_seconds' => max(0, (int) env('PROFITABILITY_SUMMARY_CACHE_TTL', 300)),
    'summary_cache_lock_seconds' => max(5, (int) env('PROFITABILITY_SUMMARY_CACHE_LOCK_SECONDS', 45)),
    'summary_cache_lock_wait_seconds' => max(1, (int) env('PROFITABILITY_SUMMARY_CACHE_LOCK_WAIT_SECONDS', 10)),

    /*
    |--------------------------------------------------------------------------
    | Relaciones explícitas y aprobadas de paquetes divididos (PASO 5.10.4)
    |--------------------------------------------------------------------------
    | Vacío por defecto: jamás se vinculan órdenes originales pack_splitted con
    | sucesoras automáticamente por SKU, cantidad, fecha o importe.
    */
    'approved_split_pack_relations' => [],
];
