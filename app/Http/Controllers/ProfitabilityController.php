<?php

namespace App\Http\Controllers;

use App\Models\MpReportImport;
use App\Services\Profitability\MercadoPagoReportImporterService;
use App\Services\Profitability\MonthlyCloseService;
use App\Services\Profitability\ProfitabilityCacheService;
use App\Services\Profitability\ProfitabilityService;
use App\Services\Profitability\ReturnCaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfitabilityController extends Controller
{
    public function __construct(
        protected ProfitabilityService $profitabilityService,
        protected ReturnCaseService $returnCaseService,
        protected MercadoPagoReportImporterService $mpImporter,
        protected MonthlyCloseService $monthlyCloseService,
        protected ?ProfitabilityCacheService $profitabilityCache = null,
    ) {}

    /**
     * Muestra el panel interactivo de rentabilidad estimada y simulador referencial de comisiones.
     * Estrictamente de solo lectura (sin llamadas HTTP externas ni escrituras en BD).
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $filters = $request->only([
            'period',
            'from',
            'to',
            'channel',
            'status',
            'account_id',
            'search',
            'commission_pct',
            'commission_base',
            'fallback_fee_pct',
            'page',
            'per_page',
        ]);

        try {
            $summary = $this->profitabilityService->getSummary($filters, $user);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error cargando módulo de Rentabilidad y Comisiones: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            $summary = $this->profitabilityService->getEmptySummary($filters, $e->getMessage());
        }

        $activeTab = $request->string('tab', 'rentabilidad')->toString();
        $returnFilters = $request->only([
            'account_id',
            'channel',
            'return_status',
            'from',
            'to',
            'return_search',
            'search',
        ]);
        $accountIdFilter = $request->string('account_id', 'all')->toString();
        $mpAccountId = ctype_digit($accountIdFilter) ? (int) $accountIdFilter : null;
        $mpImportId = $request->integer('mp_import_id');
        $closePeriodYm = $request->string('close_period', now()->format('Y-m'))->toString();

        $resolveReturns = fn (): array => $user
            ? $this->returnCaseService->listCasesForUser($user, $returnFilters)
            : ['cases' => [], 'kpis' => [], 'status_labels' => []];

        $resolveMercadoPago = function () use ($user, $mpAccountId, $mpImportId): array {
            $mpHistory = $user ? $this->mpImporter->listImportsForUser($user, $mpAccountId) : [];
            $activeMpImport = null;

            if ($user && $mpImportId > 0 && Schema::hasTable('mp_report_imports')) {
                $imp = MpReportImport::query()
                    ->with(['meliAccount:id,nickname,user_id', 'rows' => fn ($q) => $q->limit(100)])
                    ->find($mpImportId);

                if ($imp !== null && ($user->isAdmin() || (int) ($imp->meliAccount?->user_id ?? 0) === (int) $user->id)) {
                    $activeMpImport = [
                        'id' => $imp->id,
                        'meli_account_id' => $imp->meli_account_id,
                        'account_nickname' => $imp->meliAccount?->nickname ?? ('Cuenta #'.$imp->meli_account_id),
                        'report_type' => $imp->report_type,
                        'original_filename' => $imp->original_filename,
                        'detected_encoding' => $imp->detected_encoding,
                        'detected_delimiter' => $imp->detected_delimiter,
                        'currency_id' => $imp->currency_id,
                        'period_from' => $imp->period_from?->toDateString(),
                        'period_to' => $imp->period_to?->toDateString(),
                        'status' => $imp->status,
                        'total_rows' => $imp->total_rows,
                        'valid_rows' => $imp->valid_rows,
                        'duplicate_rows' => $imp->duplicate_rows,
                        'rejected_rows' => $imp->rejected_rows,
                        'matched_rows' => $imp->matched_rows,
                        'unmatched_rows' => $imp->unmatched_rows,
                        'ambiguous_rows' => $imp->ambiguous_rows,
                        'events_created' => $imp->events_created,
                        'links_created' => $imp->links_created,
                        'summary_meta' => $imp->summary_meta,
                        'rows' => $imp->rows->map(fn ($r) => [
                            'id' => $r->id,
                            'row_number' => $r->row_number,
                            'row_status' => $r->row_status,
                            'movement_category' => $r->movement_category,
                            'recognition_scope' => $r->recognition_scope,
                            'source_id' => $r->source_id,
                            'order_id' => $r->order_id,
                            'gross_amount' => $r->gross_amount_cents !== null ? round($r->gross_amount_cents / 100, 2) : null,
                            'net_amount' => $r->net_amount_cents !== null ? round($r->net_amount_cents / 100, 2) : null,
                            'currency_id' => $r->currency_id,
                            'event_date' => $r->event_date?->format('d/m/Y H:i'),
                            'validation_error' => $r->validation_error,
                            'candidate_order_ids' => $r->candidate_order_ids,
                        ])->values()->all(),
                    ];
                }
            }

            return [
                'history' => $mpHistory,
                'activeImport' => $activeMpImport,
            ];
        };

        $resolveMonthlyCloses = fn (): array => $user
            ? $this->monthlyCloseService->getDashboardSection($user, $closePeriodYm, $mpAccountId)
            : ['rules' => [], 'closes' => [], 'adjustments' => []];

        // Carga independiente / diferida (Inertia v2 defer) para secciones secundarias:
        // evita consultar devoluciones, Mercado Pago y cierres al cargar rentabilidad o cambiar de página.
        $returnsSection = $activeTab === 'devoluciones'
            ? $resolveReturns()
            : Inertia::defer($resolveReturns, 'secondary');

        $mercadoPagoSection = ($activeTab === 'mercado_pago' || $mpImportId > 0)
            ? $resolveMercadoPago()
            : Inertia::defer($resolveMercadoPago, 'secondary');

        $monthlyClosesSection = $activeTab === 'cierres'
            ? $resolveMonthlyCloses()
            : Inertia::defer($resolveMonthlyCloses, 'secondary');

        return Inertia::render('Profitability/Index', [
            'metrics' => $summary['metrics'],
            'timeline' => $summary['timeline'],
            'orders' => $summary['orders'],
            'accounts' => $summary['accounts'] ?? [],
            'filters' => array_merge($summary['filters'], [
                'return_status' => $request->string('return_status', 'all')->toString(),
                'return_search' => $request->string('return_search', '')->toString(),
                'close_period' => $closePeriodYm,
                'tab' => $activeTab,
            ]),
            'returnsSection' => $returnsSection,
            'mercadoPagoSection' => $mercadoPagoSection,
            'monthlyClosesSection' => $monthlyClosesSection,
            'deploymentMode' => [
                'official_settlements_enabled' => (bool) config('profitability.official_settlements_enabled', false),
                'mp_import_enabled' => (bool) config('profitability.mp_import_enabled', false),
                'return_restock_enabled' => (bool) config('profitability.return_restock_enabled', false),
                'limited_audit_mode' => ! (bool) config('profitability.official_settlements_enabled', false)
                    || ! (bool) config('profitability.mp_import_enabled', false)
                    || ! (bool) config('profitability.return_restock_enabled', false),
            ],
            'error' => $summary['error'] ?? null,
        ]);
    }

    /**
     * Exporta todas las órdenes con desglose financiero estimado y metadatos de calidad a CSV.
     * Estrictamente de solo lectura (sin llamadas HTTP externas ni escrituras en BD).
     */
    public function exportCsv(Request $request): StreamedResponse
    {
        $filters = $request->only([
            'period',
            'from',
            'to',
            'channel',
            'status',
            'account_id',
            'search',
            'commission_pct',
            'commission_base',
            'fallback_fee_pct',
        ]);

        $user = $request->user();
        $summary = $this->profitabilityService->getSummaryMetricsOnly($filters, $user);
        $metrics = $summary['metrics'];
        $dq = $metrics['data_quality'] ?? [];
        $summaryFilters = $summary['filters'] ?? [];

        $cacheService = $this->profitabilityCache ?? app(ProfitabilityCacheService::class);
        $userScope = $cacheService->resolveUserScope($user);
        $streamFilters = $filters;
        if ($userScope['accessible_account_ids'] !== null) {
            $streamFilters['_accessible_account_ids'] = $userScope['accessible_account_ids'];
        }

        $filename = 'rentabilidad_estimada_comisiones_'.now()->format('Ymd_His').'.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        return response()->stream(function () use ($streamFilters, $metrics, $dq, $summaryFilters) {
            $handle = fopen('php://output', 'w');

            // UTF-8 BOM para apertura correcta con acentos en Excel
            fputs($handle, "\xEF\xBB\xBF");

            $fmtNullable = static fn (?float $val, string $emptyLabel = 'DESCONOCIDO'): string => $val !== null
                ? number_format($val, 2, '.', '')
                : $emptyLabel;

            // Protección contra CSV Injection en campos de texto exportados
            $safeText = static function (mixed $val): string {
                $str = (string) ($val ?? '');
                if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                    return "'".$str;
                }

                return $str;
            };

            fputcsv($handle, ['REPORTE DE RENTABILIDAD ESTIMADA (SIN CONCILIACION FINANCIERA COMPLETA)']);
            fputcsv($handle, ['Aviso:', 'Cifras estimadas de referencia. Las devoluciones/cancelaciones estan pendientes de calculo definitivo y NO equivalen a perdida $0.']);
            fputcsv($handle, ['Periodo:', $summaryFilters['period_label'] ?? '']);
            fputcsv($handle, ['Fecha de emision:', now()->format('d/m/Y H:i:s')]);
            fputcsv($handle, ['Canal seleccionado:', strtoupper((string) ($summaryFilters['channel'] ?? 'all'))]);
            fputcsv($handle, ['Cuenta ML seleccionada:', ($summaryFilters['account_id'] ?? 'all') === 'all' ? 'TODAS' : ('ID '.$summaryFilters['account_id'])]);
            fputcsv($handle, ['Total Ordenes:', $metrics['total_orders_count']]);
            fputcsv($handle, ['Ordenes Activas/Entregadas:', $metrics['delivered_orders_count']]);
            fputcsv($handle, ['Ordenes Canceladas/Devueltas (Pendientes calculo definitivo):', $metrics['cancelled_returned_count']]);
            $fmtSummaryMoney = static function (?float $val, string $prefix = '$', bool $isPartial = false): string {
                if ($val === null) {
                    return 'DESCONOCIDO (sin datos confirmados)';
                }

                return $prefix.number_format($val, 2).($isPartial ? ' (PARCIAL - incluye ordenes desconocidas)' : '');
            };

            fputcsv($handle, ['Venta Bruta Total:', '$'.number_format($metrics['total_sales_gross'], 2)]);
            fputcsv($handle, ['Exposicion Bruta Devoluciones / Cancelaciones (Pendiente):', '-$'.number_format($metrics['total_returns_amount'], 2)]);
            fputcsv($handle, ['Venta Neta Activa:', '$'.number_format($metrics['total_sales_net'], 2)]);
            fputcsv($handle, ['Comisiones Mercado Libre (Cargo por venta):', '-$'.number_format($metrics['total_meli_fees'], 2)]);
            fputcsv($handle, ['Envios a Cargo del Vendedor ML (Prorrateado si pack):', $fmtSummaryMoney($metrics['total_shipping_fees'] ?? null, '-$', (bool) ($dq['total_shipping_fees_is_partial'] ?? false))]);
            fputcsv($handle, ['ISR Retenido ML (Flujo de efectivo):', $fmtSummaryMoney($metrics['total_isr_fees'] ?? null, '-$', (bool) ($dq['total_taxes_fees_is_partial'] ?? false))]);
            fputcsv($handle, ['IVA Retenido ML (Flujo de efectivo):', $fmtSummaryMoney($metrics['total_iva_fees'] ?? null, '-$', (bool) ($dq['total_taxes_fees_is_partial'] ?? false))]);
            fputcsv($handle, ['Total Retenciones Fiscales ML (Flujo, no gasto definitivo):', $fmtSummaryMoney($metrics['total_taxes_fees'] ?? null, '-$', (bool) ($dq['total_taxes_fees_is_partial'] ?? false))]);
            fputcsv($handle, ['TOTAL ESTIMADO A RECIBIR EN MERCADO LIBRE:', $fmtSummaryMoney($metrics['total_meli_net_received'] ?? null, '$', (bool) ($dq['total_taxes_fees_is_partial'] ?? false) || (bool) ($dq['total_shipping_fees_is_partial'] ?? false))]);
            fputcsv($handle, ['Costo Mercancia (SYSCOM/Llantas):', $fmtSummaryMoney($metrics['total_product_cost'] ?? null, '-$', (bool) ($dq['total_product_cost_is_partial'] ?? false))]);
            $opRec = is_array($metrics['operating_reconciliation'] ?? null) ? $metrics['operating_reconciliation'] : [];
            $cov = is_array($metrics['coverage'] ?? null) ? $metrics['coverage'] : [];
            $opCov = is_array($cov['operating'] ?? null) ? $cov['operating'] : [];
            $cfCov = is_array($cov['cashflow'] ?? null) ? $cov['cashflow'] : [];
            $pb = is_array($metrics['profit_breakdown'] ?? null) ? $metrics['profit_breakdown'] : [];

            fputcsv($handle, ['UTILIDAD OPERATIVA ESTIMADA (ANTES DE RETENCIONES):', $fmtSummaryMoney($metrics['total_operating_profit_estimated'] ?? null, '$', (bool) ($opCov['is_partial'] ?? false))]);
            fputcsv($handle, ['Cobertura Utilidad Operativa (pedidos / ventas):', ($opCov['included_count'] ?? 0).'/'.($opCov['total_active_count'] ?? 0).' ('.($opCov['orders_coverage_pct'] ?? 100).'%) | Ventas: '.($opCov['sales_coverage_pct'] ?? 100).'% | Evaluacion cuadre: '.($opRec['evaluation_status'] ?? 'exact_match')]);
            if (! empty($opRec['has_bridge_difference'])) {
                $bridgeLabel = ($opRec['bridge_amount'] ?? null) !== null
                    ? '$'.number_format((float) $opRec['bridge_amount'], 2)
                    : 'DESCONOCIDO (no evaluable)';
                fputcsv($handle, ['Puente de cuadre Utilidad Operativa (activas excluidas por bloqueo/faltantes):', $bridgeLabel.' ('.($opRec['excluded_orders_count'] ?? 0).' ordenes excluidas)']);
            }
            $econBase = is_array($pb['economic_base_breakdown'] ?? null) ? $pb['economic_base_breakdown'] : [];
            $retClass = is_array($pb['returns_classification'] ?? null) ? $pb['returns_classification'] : [];
            fputcsv($handle, ['Utilidad Operativa Verificada vs Estimada (conjuntos disjuntos):', $fmtSummaryMoney($pb['operating_profit_verified']['amount'] ?? null).' ('.($pb['operating_profit_verified']['orders_count'] ?? 0).' ord.) / '.$fmtSummaryMoney($pb['operating_profit_estimated_only']['amount'] ?? null).' ('.($pb['operating_profit_estimated_only']['orders_count'] ?? 0).' ord.)']);
            fputcsv($handle, ['Base Economica Neta Verificada (positivas - perdidas activas - perdidas definitivas devoluciones):', $fmtSummaryMoney($econBase['net_verified_economic_base'] ?? null).' | Positivas: $'.number_format((float) ($econBase['verified_positive_profit'] ?? 0), 2).' | Perd. activas: -$'.number_format((float) ($econBase['verified_active_losses'] ?? 0), 2).' | Perd. def. dev.: -$'.number_format((float) ($econBase['returns_definitive_losses'] ?? 0), 2).' | Recup. mercancia: $'.number_format((float) ($econBase['confirmed_merchandise_recoveries'] ?? 0), 2)]);
            fputcsv($handle, ['Clasificacion Disjunta Devoluciones (pend. fisica / pend. financiera / canc. sin perdida / res. con perdida / res. sin perdida):', ($retClass['pending_physical_recovery']['orders_count'] ?? 0).' / '.($retClass['pending_financial_resolution']['orders_count'] ?? 0).' / '.($retClass['cancellations_without_proven_loss']['orders_count'] ?? 0).' / '.($retClass['resolved_with_definitive_loss']['orders_count'] ?? 0).' / '.($retClass['resolved_without_loss']['orders_count'] ?? 0)]);
            fputcsv($handle, ['Divisiones Paquete y Cancelaciones sin Adquisicion Comprobada (admin. vinculada / pend. vinculacion / sin compra comprobada):', ($retClass['administrative_split_pack_linked']['orders_count'] ?? 0).' / '.($retClass['administrative_split_pack_pending_link']['orders_count'] ?? 0).' / '.($retClass['cancellations_without_confirmed_purchase']['orders_count'] ?? 0).' (costo catalogo ref: $'.number_format((float) ($retClass['cancellations_without_confirmed_purchase']['estimated_catalog_cost'] ?? 0), 2).', costo incurrido: DESCONOCIDO)']);
            $spSummary = is_array($pb['split_pack_summary'] ?? null) ? $pb['split_pack_summary'] : [];
            if (($spSummary['rejected_relations_count'] ?? 0) > 0) {
                $rejDesc = array_map(
                    static fn (array $r): string => ($r['original_order_id'] ?: 'sin_id').':'.($r['reason'] ?? 'rejected'),
                    is_array($spSummary['rejected_relations'] ?? null) ? $spSummary['rejected_relations'] : []
                );
                fputcsv($handle, ['Relaciones Division Paquete Rechazadas ('.$spSummary['rejected_relations_count'].'):', $safeText(implode(' | ', $rejDesc))]);
            }
            fputcsv($handle, ['Utilidad Operativa del Subconjunto con Informacion Fiscal:', $fmtSummaryMoney($cfCov['operating_profit_subset'] ?? null, '$', (bool) ($cfCov['is_partial'] ?? false))]);
            fputcsv($handle, ['Retenciones del Subconjunto Fiscal:', $fmtSummaryMoney($cfCov['taxes_subset'] ?? null, '-$', (bool) ($cfCov['is_partial'] ?? false))]);
            fputcsv($handle, ['FLUJO NETO ESTIMADO DEL SUBCONJUNTO FISCAL:', $fmtSummaryMoney($metrics['total_net_profit'] ?? null, '$', (bool) ($cfCov['is_partial'] ?? false))]);
            fputcsv($handle, ['Cobertura Flujo Neto (pedidos / ventas):', ($cfCov['included_count'] ?? 0).'/'.($cfCov['total_active_count'] ?? 0).' ('.($cfCov['orders_coverage_pct'] ?? 100).'%) | Ventas: '.($cfCov['sales_coverage_pct'] ?? 100).'%']);
            fputcsv($handle, ['Margen Estimado tras Retenciones (sobre subconjunto fiscal):', $metrics['profit_margin_pct'] !== null ? ($metrics['profit_margin_pct'].'%') : 'DESCONOCIDO']);
            fputcsv($handle, ['Base Elegible para Comisiones:', $fmtSummaryMoney($pb['commission_eligible']['base_amount'] ?? null).' ('.($pb['commission_eligible']['orders_count'] ?? 0).' ordenes verificadas; '.($pb['commission_eligible']['excluded_orders_count'] ?? 0).' excluidas; estado: '.($pb['commission_eligible']['period_completeness'] ?? 'none_verified').')']);
            fputcsv($handle, []);
            fputcsv($handle, ['INDICADORES DE CALIDAD DE DATOS:']);
            fputcsv($handle, ['Costo confirmado / estimado / desconocido:', ($dq['cost_confirmed_count'] ?? 0).' / '.($dq['cost_estimated_count'] ?? 0).' / '.($dq['cost_unknown_count'] ?? 0)]);
            fputcsv($handle, ['Envio confirmado / estimado / desconocido:', ($dq['shipping_confirmed_count'] ?? 0).' / '.($dq['shipping_estimated_count'] ?? 0).' / '.($dq['shipping_unknown_count'] ?? 0)]);
            fputcsv($handle, ['Retenciones reales / estimadas perfil / desconocidas:', ($dq['taxes_real_count'] ?? 0).' / '.($dq['taxes_estimated_count'] ?? 0).' / '.($dq['taxes_unknown_count'] ?? 0)]);
            fputcsv($handle, ['Ordenes pendientes de conciliacion:', $dq['pending_reconciliation_count'] ?? 0]);
            fputcsv($handle, ['Ordenes Syscom con folio / sin folio (clasificadas por catalogo/SKU):', ($dq['syscom_with_folio_count'] ?? 0).' / '.($dq['syscom_without_folio_count'] ?? 0)]);
            fputcsv($handle, ['Ordenes sin snapshot historico de costo:', $dq['missing_historical_cost_snapshot_count'] ?? 0]);
            fputcsv($handle, ['Ordenes con comision ML por hipotesis (sin evidencia ML):', $dq['hypothesis_fee_orders_count'] ?? 0]);
            fputcsv($handle, ['Modalidad de venta (Convencional / Reventa ML / Pendiente clasificacion):', ($dq['conventional_orders_count'] ?? 0).' / '.($dq['reventa_orders_count'] ?? 0).' / '.($dq['pending_classification_orders_count'] ?? 0)]);
            fputcsv($handle, []);
            fputcsv($handle, ['SIMULACION REFERENCIAL DE COMISION (NO HABILITA CIERRE NI PAGO):']);
            fputcsv($handle, ['Base de calculo:', $metrics['commission']['base_label']]);
            fputcsv($handle, ['Importe base:', $fmtSummaryMoney($metrics['commission']['base_amount'] ?? null)]);
            fputcsv($handle, ['Porcentaje simulado:', $metrics['commission']['rate_pct'].'%']);
            fputcsv($handle, ['Comision referencial estimada:', $fmtSummaryMoney($metrics['commission']['user_amount'] ?? null)]);
            fputcsv($handle, ['Remanente estimado empresa (mismo universo):', $fmtSummaryMoney($metrics['commission']['company_amount'] ?? null)]);
            if (! empty($metrics['commission']['total_remainder_is_unknown']) && ($metrics['commission']['comparable_subset_remainder'] ?? null) !== null) {
                fputcsv($handle, ['Remanente subconjunto comparable con utilidad calculable:', '$'.number_format((float) $metrics['commission']['comparable_subset_remainder'], 2)]);
            }
            if (! empty($metrics['commission']['warning'])) {
                fputcsv($handle, ['Advertencia simulador:', $metrics['commission']['warning']]);
            }
            fputcsv($handle, []);
            fputcsv($handle, [
                'ID Orden ML',
                'Cuenta ML',
                'ID Venta / Pack ML',
                'ID Envio ML',
                'Fecha',
                'Canal',
                'Modalidad Venta',
                'Confianza Modalidad',
                'Origen Modalidad',
                'Base Ingreso',
                'Folio Syscom',
                'Producto / Publicacion',
                'SKU',
                'Cant Comercial',
                'Piezas Fisicas',
                'Estado ML',
                'Estado Envio',
                'Cancelada/Devuelta',
                'Motivo Cancelacion',
                'Precio Publicacion (MXN)',
                'Pagado Comprador (MXN)',
                'Ingreso Vendedor / Venta Bruta (MXN)',
                'Comision ML (MXN)',
                'Fuente Comision ML',
                'Envio Vendedor ML (MXN)',
                'Estado Costo Envio',
                'Envio Compartido (Ordenes)',
                'ISR Retenido ML (MXN)',
                'IVA Retenido ML (MXN)',
                'Total Retenciones ML (MXN)',
                'Estado Retenciones',
                'Total Estimado a Recibir ML (MXN)',
                'Costo Compra (MXN)',
                'Estado Costo Compra',
                'Evidencia Historica Costo',
                'Utilidad Operativa Estimada Antes Retenciones (MXN)',
                'Flujo Neto Estimado Tras Retenciones (MXN)',
                'Margen Estimado %',
                'Pendiente Conciliacion',
                'Comision Original ML (MXN)',
                'Comision Bonificada ML (MXN)',
                'Comision Neta ML (MXN)',
                'Envio Ida ML (MXN)',
                'Envio Bonificado ML (MXN)',
                'Envio Devolucion Informado ML (MXN)',
                'Envio Devolucion Conciliado ML (MXN)',
                'IVA Retenido Original ML (MXN)',
                'IVA Reembolsado ML (MXN)',
                'ISR Retenido Original ML (MXN)',
                'ISR Reembolsado ML (MXN)',
                'Estado Devolucion',
                'Estado Conciliacion Ledger',
                'Ajuste Cross-Month',
                'Estado Calidad Economica',
                'Motivos Pendientes',
                'Reembolso Comprador Confirmado (MXN)',
                'Utilidad Operativa Conciliada (MXN)',
                'Perdida Definitiva Consolidada (MXN)',
                'Valor Recuperable Activo (MXN)',
                'Flujo Efectivo Conciliado (MXN)',
                'Tipo Cancelacion Economica',
                'Estado Division Paquete',
                'Costo Estimado Catalogo Ref (MXN)',
                'Costo Incurrido Confirmado (MXN)',
                'Diferencia Costo Division (MXN)',
            ]);

            $bridgeAuditRows = [];
            $this->profitabilityService->forEachProcessedOrderChunk($streamFilters, function ($chunkAll, $chunkFiltered) use ($handle, $fmtNullable, $safeText, &$bridgeAuditRows): void {
                foreach ($chunkFiltered as $order) {
                    $isReturned = (bool) $order['is_cancelled_or_returned'];
                    $pendingLabel = $isReturned ? 'PENDIENTE_CALCULO_DEVOLUCION' : 'DESCONOCIDO';
                    $cons = $order['consolidated'] ?? [];

                    fputcsv($handle, [
                    $order['order_id'],
                    $safeText($order['account_nickname'] ?? 'Sin cuenta'),
                    $safeText($order['pack_id'] ?? $order['display_id'] ?? $order['order_id']),
                    $safeText($order['shipping_id'] ?? '—'),
                    $order['created_at'],
                    $order['channel_label'],
                    $safeText($order['sale_modality_label'] ?? 'Convencional'),
                    $safeText($order['sale_modality_confidence'] ?? 'confirmed'),
                    $safeText($order['sale_modality_source'] ?? 'conventional_default'),
                    $safeText($order['revenue_basis_label'] ?? 'Venta bruta convencional'),
                    $safeText($order['syscom_order_folio'] ?? '—'),
                    $safeText($order['title']),
                    $safeText($order['sku']),
                    $order['quantity'],
                    $order['physical_units'] ?? $order['quantity'],
                    $order['status'],
                    $order['shipping_status'],
                    $isReturned ? 'SI (Pendiente calculo definitivo)' : 'NO (Activa)',
                    $order['cancellation_reason'] ?? '',
                    $fmtNullable($order['listing_price'] ?? null, 'NO_DISPONIBLE'),
                    $fmtNullable($order['buyer_paid_amount'] ?? null, 'NO_DISPONIBLE'),
                    number_format((float) ($order['seller_revenue'] ?? $order['gross_sale']), 2, '.', ''),
                    number_format((float) $order['meli_fee'], 2, '.', ''),
                    $safeText($order['meli_fee_label'] ?? ($order['meli_fee_source'] ?? 'unknown')),
                    $fmtNullable($order['shipping_fee'], $pendingLabel),
                    $order['shipping_cost_status'] ?? 'unknown',
                    $order['shipping_shared_orders_count'] ?? 1,
                    $fmtNullable($order['isr_fee'], $pendingLabel),
                    $fmtNullable($order['iva_fee'], $pendingLabel),
                    $fmtNullable($order['taxes_fee'], $pendingLabel),
                    $order['tax_status'] ?? 'unknown',
                    $fmtNullable($order['meli_net_received'], $pendingLabel),
                    $fmtNullable($order['product_cost'], $pendingLabel),
                    $order['cost_status'] ?? 'unknown',
                    ($order['cost_has_historical_evidence'] ?? false) ? 'SI' : 'NO (Catalogo actual)',
                    $fmtNullable($order['operating_profit_estimated'], $pendingLabel),
                    $fmtNullable($order['net_profit'], $pendingLabel),
                    $order['profit_margin_pct'] !== null ? number_format((float) $order['profit_margin_pct'], 2, '.', '').'%' : $pendingLabel,
                    ($order['is_pending_reconciliation'] ?? true) ? 'SI' : 'NO',
                    $fmtNullable($order['commission_original'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['commission_bonus'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['commission_net'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['shipping_outbound'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['shipping_bonus'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['shipping_return_informed'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['shipping_return_reconciled'] ?? null, 'NO_CONCILIADO'),
                    $fmtNullable($order['tax_iva_original'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['tax_iva_refunded'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['tax_isr_original'] ?? null, 'NO_OBSERVADO'),
                    $fmtNullable($order['tax_isr_refunded'] ?? null, 'NO_OBSERVADO'),
                    $order['return_status'] ?? 'none',
                    $order['reconciliation_status'] ?? 'pending',
                    ($order['has_cross_month_adjustments'] ?? false) ? 'SI' : 'NO',
                    $cons['quality_state'] ?? 'estimada',
                    implode(' | ', $cons['pending_reasons'] ?? []),
                    $fmtNullable($cons['buyer_refund_confirmed'] ?? null, 'SIN_CONFIRMAR'),
                    $fmtNullable($cons['operating_profit_reconciled'] ?? null, 'PENDIENTE'),
                    $fmtNullable($cons['definitive_loss'] ?? null, 'PENDIENTE'),
                    $fmtNullable($cons['recoverable_merchandise_asset'] ?? null, 'PENDIENTE'),
                        $fmtNullable($cons['reconciled_cashflow'] ?? null, 'PENDIENTE_EFECTIVO'),
                        $safeText($order['economic_cancellation_label'] ?? '—'),
                        $safeText($order['split_pack_role'] ?? 'none'),
                        $fmtNullable($order['estimated_catalog_cost'] ?? null, 'NO_APLICA'),
                        $fmtNullable($order['incurred_acquisition_cost'] ?? null, 'DESCONOCIDO'),
                        $fmtNullable($order['split_pack_cost_difference'] ?? null, 'NO_APLICA'),
                    ]);

                    if (! $isReturned && ($order['operating_profit_estimated'] ?? null) === null) {
                        $bridgeAuditRows[] = ProfitabilityService::buildBridgeAuditRow($order);
                    }
                }
            });

            // P1-02: Evidencia auditable por pedido del puente de cuadre operativo (sin inflar la caché ni consultas N+1)
            if ($bridgeAuditRows !== []) {
                fputcsv($handle, []);
                fputcsv($handle, ['DETALLE AUDITABLE DE ORDENES ACTIVAS EXCLUIDAS DEL CUADRE OPERATIVO (PUENTE):']);
                fputcsv($handle, ['Numero Pedido', 'Cuenta', 'Canal', 'Motivo Exclusion', 'Venta', 'Costo', 'Comision ML', 'Envio ML', 'Contribucion Aritmetica Puente']);
                foreach ($bridgeAuditRows as $bRow) {
                    fputcsv($handle, [
                        $bRow['order_id'],
                        $safeText($bRow['account_nickname']),
                        $safeText($bRow['channel']),
                        $bRow['exclusion_reason'],
                        number_format((float) $bRow['gross_sale'], 2, '.', ''),
                        $fmtNullable($bRow['product_cost'], 'DESCONOCIDO'),
                        number_format((float) $bRow['meli_fee'], 2, '.', ''),
                        $fmtNullable($bRow['shipping_fee'], 'DESCONOCIDO'),
                        $fmtNullable($bRow['bridge_arithmetic_contribution'], 'DESCONOCIDO'),
                    ]);
                }
            }

            fclose($handle);
        }, 200, $headers);
    }
}
