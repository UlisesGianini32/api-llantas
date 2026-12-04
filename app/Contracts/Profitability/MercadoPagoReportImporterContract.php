<?php

namespace App\Contracts\Profitability;

use App\Models\MeliAccount;

/**
 * Contrato propuesto para el futuro importador de reportes oficiales de Mercado Pago
 * (Settlement / Release CSV o archivo oficial exportado por la cuenta autorizada).
 *
 * RESTRICCIONES ARQUITECTÓNICAS (PASO 3.3):
 * - NO implementa todavía el importador productivo.
 * - NO utiliza tokens OAuth de Mercado Libre contra api.mercadopago.com sin autorización y documentación explícita.
 * - Su objetivo en fase posterior será aportar evidencia monetaria autoritativa de:
 *   1) Importes efectivamente reembolsados al comprador (reembolsos parciales y múltiples pagos).
 *   2) Movimientos reales de efectivo liberado/depositado para completar `reconciled_cashflow_cents`.
 */
interface MercadoPagoReportImporterContract
{
    /**
     * Parsea un archivo oficial de reporte de Mercado Pago (sin escribir en BD)
     * devolviendo filas normalizadas en centavos enteros.
     *
     * Estructura esperada por fila normalizada:
     * - mp_operation_id: string (ID único de operación MP)
     * - external_reference_order_id: ?string (ID de orden ML vinculada)
     * - movement_type: 'payment'|'refund'|'chargeback'|'release'|'withholding'|'fee'|'unknown'
     * - gross_amount_cents: int
     * - net_amount_cents: int
     * - currency_id: string ('MXN')
     * - settlement_date: string (ISO-8601)
     * - accounting_period: string ('YYYY-MM')
     *
     * @return list<array<string, mixed>>
     */
    public function parseOfficialReport(string $filePath, MeliAccount $account): array;

    /**
     * Simula la importación validando coincidencias con órdenes locales e idempotencia sin escribir en BD.
     *
     * @param  list<array<string, mixed>>  $normalizedRows
     * @return array{matched_orders: int, unmatched_rows: int, planned_events: int, duplicate_events: int}
     */
    public function dryRunImport(array $normalizedRows, MeliAccount $account): array;

    /**
     * Persiste idempotentemente los eventos autoritativos de efectivo/reembolso en `financial_source_events`
     * y dispara el recálculo de conciliación económica por orden afectada.
     *
     * @param  list<array<string, mixed>>  $normalizedRows
     * @return array{events_created: int, events_skipped: int, orders_recalculated: int}
     */
    public function importConfirmedMovements(array $normalizedRows, MeliAccount $account): array;
}
