<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Control de activación de reingreso de mercancía recuperada a inventario
    |--------------------------------------------------------------------------
    | Deshabilitado por defecto hasta autorización explícita (PASO 3.5).
    | Cuando es false, únicamente se permiten previsualizaciones sin escrituras
    | y registros de valoración económica; los reingresos físicos permanecen bloqueados.
    */
    'return_restock_enabled' => (bool) env('PROFITABILITY_RETURN_RESTOCK_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Zona horaria contable para cortes de cierres mensuales (YYYY-MM)
    |--------------------------------------------------------------------------
    */
    'accounting_timezone' => (string) env('PROFITABILITY_ACCOUNTING_TIMEZONE', 'America/Hermosillo'),
];
