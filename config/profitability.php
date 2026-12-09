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
];
