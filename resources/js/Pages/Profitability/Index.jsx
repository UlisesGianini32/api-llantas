import { Head, Link, router } from '@inertiajs/react'
import { useState, useMemo } from 'react'
import AppShell from '@/Components/layout/AppShell'
import Pagination from '@/Components/ui/Pagination'

function formatMoney(amount) {
    if (amount === null || amount === undefined || Number.isNaN(Number(amount))) {
        return '—'
    }
    const val = Number(amount)
    return new Intl.NumberFormat('es-MX', {
        style: 'currency',
        currency: 'MXN',
        minimumFractionDigits: 2,
    }).format(val)
}

function formatPercent(val) {
    if (val === null || val === undefined || Number.isNaN(Number(val))) {
        return '—'
    }
    const n = Number(val)
    return `${n.toFixed(1)}%`
}

function StatusPill({ label, tone = 'slate' }) {
    const tones = {
        emerald: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300',
        amber: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300',
        rose: 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300',
        sky: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300',
        purple: 'bg-purple-100 text-purple-800 dark:bg-purple-950 dark:text-purple-300',
        slate: 'bg-slate-100 text-slate-700 dark:bg-neutral-800 dark:text-neutral-300',
    }
    return (
        <span className={`inline-flex items-center rounded-md px-1.5 py-0.5 text-[10px] font-semibold ${tones[tone] || tones.slate}`}>
            {label}
        </span>
    )
}

function StatCard({ title, value, subtitle, badge, badgeColor = 'bg-slate-100 text-slate-700 dark:bg-neutral-800 dark:text-neutral-300', accentBorder = 'border-slate-200/80 dark:border-neutral-800/80', isHighlight = false, highlightBg = '' }) {
    return (
        <div className={`relative overflow-hidden rounded-2xl border p-5 shadow-xs transition-all duration-200 hover:-translate-y-0.5 hover:shadow-md ${accentBorder} ${isHighlight ? highlightBg : 'bg-white dark:bg-neutral-900'}`}>
            <div className="flex items-center justify-between gap-2">
                <span className="text-xs font-semibold uppercase tracking-wider text-slate-500 dark:text-neutral-400">{title}</span>
                {badge && (
                    <span className={`rounded-md px-2 py-0.5 text-[11px] font-bold ${badgeColor}`}>
                        {badge}
                    </span>
                )}
            </div>
            <p className="mt-3 text-2xl font-black tracking-tight text-slate-900 dark:text-white md:text-3xl">{value}</p>
            {subtitle && <p className="mt-1 text-xs text-slate-500 dark:text-neutral-400">{subtitle}</p>}
        </div>
    )
}

export default function ProfitabilityIndex({ metrics = {}, timeline = [], orders = { data: [] }, accounts = [], filters = {}, returnsSection = { cases: [], kpis: {}, status_labels: {} }, mercadoPagoSection = { history: [], activeImport: null }, monthlyClosesSection = { rules: [], closes: [], adjustments: [] }, deploymentMode = { official_settlements_enabled: false, mp_import_enabled: false, return_restock_enabled: false, limited_audit_mode: true }, error = null }) {
    const [period, setPeriod] = useState(filters.period || 'este_mes')
    const [from, setFrom] = useState(filters.from || '')
    const [to, setTo] = useState(filters.to || '')
    const [channel, setChannel] = useState(filters.channel || 'all')
    const [status, setStatus] = useState(filters.status || 'all')
    const [accountId, setAccountId] = useState(String(filters.account_id || 'all'))
    const [search, setSearch] = useState(filters.search || '')
    const [returnStatus, setReturnStatus] = useState(filters.return_status || 'all')
    const [returnSearch, setReturnSearch] = useState(filters.return_search || '')
    const [mpAccountId, setMpAccountId] = useState(String(accounts?.[0]?.id || ''))
    const [mpFile, setMpFile] = useState(null)
    const [mpUploading, setMpUploading] = useState(false)
    const [closePeriod, setClosePeriod] = useState(filters.close_period || new Date().toISOString().slice(0, 7))
    const [simSyscomPct, setSimSyscomPct] = useState(10)
    const [simLlantasPct, setSimLlantasPct] = useState(8)
    const [fallbackFeePct] = useState(filters.fallback_fee_pct ?? 15)

    // Simulador referencial en cliente (NO habilita cierres ni pagos de comisiones)
    const [commissionPct, setCommissionPct] = useState(Number(filters.commission_pct ?? 10))
    const [commissionBase, setCommissionBase] = useState(filters.commission_base || 'operating_profit')

    const dq = metrics.data_quality || {}
    const opRec = metrics.operating_reconciliation || {}
    const opCov = metrics.coverage?.operating || {}
    const cfCov = metrics.coverage?.cashflow || {}
    const profitBreakdown = metrics.profit_breakdown || {}
    const eligibleInfo = profitBreakdown.commission_eligible || {}
    const econBase = profitBreakdown.economic_base_breakdown || {}
    const retClass = profitBreakdown.returns_classification || {}

    const simulationState = useMemo(() => {
        const totalActive = Number(metrics.delivered_orders_count || 0)
        const opTotal = metrics.total_operating_profit_estimated !== null && metrics.total_operating_profit_estimated !== undefined
            ? Number(metrics.total_operating_profit_estimated)
            : null
        const netSales = Number(metrics.total_sales_net || 0)
        const netCashflow = metrics.total_net_profit !== null && metrics.total_net_profit !== undefined
            ? Number(metrics.total_net_profit)
            : null
        const hasVerifiedBase = Boolean(eligibleInfo.has_verified_base)
        const eligibleBase = eligibleInfo.base_amount !== null && eligibleInfo.base_amount !== undefined
            ? Number(eligibleInfo.base_amount)
            : null
        const eligibleCount = Number(eligibleInfo.orders_count || 0)
        const periodCompleteness = String(eligibleInfo.period_completeness || 'none_verified')
        const opExcluded = Number(opCov.excluded_count || 0)
        const opIncluded = Number(opCov.included_count || 0)
        const opSalesIncluded = Number(opCov.sales_included || 0)

        if (commissionBase === 'operating_profit') {
            if (hasVerifiedBase && eligibleBase !== null) {
                const userComm = eligibleBase > 0 ? Math.round(Math.round(eligibleBase * 100) * (commissionPct / 100)) / 100 : 0
                const remainder = Math.round(Math.round(eligibleBase * 100) - Math.round(userComm * 100)) / 100
                const sharePct = eligibleBase > 0 ? Math.round((remainder / eligibleBase) * 1000) / 10 : (remainder < 0 ? 0 : 100)
                return {
                    baseAmount: eligibleBase,
                    userCommission: userComm,
                    companyProfit: remainder,
                    companySharePct: sharePct,
                    comparableSubsetRemainder: remainder,
                    totalRemainderIsUnknown: false,
                    baseLabel: periodCompleteness === 'complete'
                        ? 'base económica neta verificada (referencial)'
                        : `base económica neta verificada parcial (${eligibleCount}/${totalActive} activas)`,
                    isReferentialOnly: true,
                    warning: eligibleBase <= 0
                        ? 'La base económica neta verificada (descontando pérdidas definitivas) es cero o negativa; no corresponde comisión positiva.'
                        : (periodCompleteness !== 'complete'
                            ? `Base verificada parcial (${eligibleCount}/${totalActive} activas); solo referencial, no apta para liquidación definitiva.`
                            : null),
                }
            }

            if (opTotal !== null) {
                const userComm = opTotal > 0 ? Math.round(Math.round(opTotal * 100) * (commissionPct / 100)) / 100 : 0
                const remainder = Math.round(Math.round(opTotal * 100) - Math.round(userComm * 100)) / 100
                const sharePct = opTotal > 0 ? Math.round((remainder / opTotal) * 1000) / 10 : (remainder < 0 ? 0 : 100)
                return {
                    baseAmount: opTotal,
                    userCommission: userComm,
                    companyProfit: remainder,
                    companySharePct: sharePct,
                    comparableSubsetRemainder: remainder,
                    totalRemainderIsUnknown: false,
                    baseLabel: 'utilidad operativa estimada (sin base verificada · referencial)',
                    isReferentialOnly: true,
                    warning: 'No existe base económica verificada en el periodo; simulación referencial sobre utilidad operativa estimada.',
                }
            }

            return {
                baseAmount: null,
                userCommission: null,
                companyProfit: null,
                companySharePct: null,
                comparableSubsetRemainder: null,
                totalRemainderIsUnknown: true,
                baseLabel: 'utilidad operativa (desconocida)',
                isReferentialOnly: true,
                warning: totalActive > 0 ? 'Ninguna venta activa tiene utilidad operativa calculable.' : null,
            }
        }

        if (commissionBase === 'sales') {
            const userComm = netSales > 0 ? Math.round(Math.round(netSales * 100) * (commissionPct / 100)) / 100 : 0
            if (totalActive === 0) {
                return {
                    baseAmount: 0,
                    userCommission: 0,
                    companyProfit: 0,
                    companySharePct: 100,
                    comparableSubsetRemainder: 0,
                    totalRemainderIsUnknown: false,
                    baseLabel: 'ventas netas activas',
                    isReferentialOnly: true,
                    warning: null,
                }
            }

            if (opExcluded === 0 && opTotal !== null) {
                const remainder = Math.round(Math.round(opTotal * 100) - Math.round(userComm * 100)) / 100
                const sharePct = opTotal > 0 ? Math.round((remainder / opTotal) * 1000) / 10 : (remainder < 0 ? 0 : 100)
                return {
                    baseAmount: netSales,
                    userCommission: userComm,
                    companyProfit: remainder,
                    companySharePct: sharePct,
                    comparableSubsetRemainder: remainder,
                    totalRemainderIsUnknown: false,
                    baseLabel: 'ventas netas activas (remanente vs utilidad operativa)',
                    isReferentialOnly: true,
                    warning: remainder < 0 ? 'La comisión simulada sobre ventas netas supera la utilidad operativa (remanente negativo).' : null,
                }
            }

            const subsetComm = opSalesIncluded > 0 ? Math.round(Math.round(opSalesIncluded * 100) * (commissionPct / 100)) / 100 : 0
            const comparableRem = opTotal !== null && opIncluded > 0
                ? Math.round(Math.round(opTotal * 100) - Math.round(subsetComm * 100)) / 100
                : null
            return {
                baseAmount: netSales,
                userCommission: userComm,
                companyProfit: null,
                companySharePct: null,
                comparableSubsetRemainder: comparableRem,
                totalRemainderIsUnknown: true,
                baseLabel: `ventas netas activas (${totalActive} activas · ${opIncluded} con utilidad calculable)`,
                isReferentialOnly: true,
                warning: comparableRem !== null
                    ? `La comisión abarca ${totalActive} ventas activas, pero ${opExcluded} orden(es) no tienen utilidad calculable. Remanente total desconocido (subconjunto comparable: ${formatMoney(comparableRem)}).`
                    : `La comisión abarca ${totalActive} ventas activas, pero ninguna tiene utilidad operativa calculable. Remanente total desconocido.`,
            }
        }

        const cfIncluded = Number(cfCov.included_count || 0)
        if (netCashflow === null) {
            return {
                baseAmount: null,
                userCommission: null,
                companyProfit: null,
                companySharePct: null,
                comparableSubsetRemainder: null,
                totalRemainderIsUnknown: true,
                baseLabel: 'flujo neto estimado (sin datos fiscales)',
                isReferentialOnly: true,
                warning: totalActive > 0 ? `Ninguna de las ${totalActive} ventas activas cuenta con información fiscal disponible.` : null,
            }
        }

        const userComm = netCashflow > 0 ? Math.round(Math.round(netCashflow * 100) * (commissionPct / 100)) / 100 : 0
        const remainder = Math.round(Math.round(netCashflow * 100) - Math.round(userComm * 100)) / 100
        const sharePct = netCashflow > 0 ? Math.round((remainder / netCashflow) * 1000) / 10 : (remainder < 0 ? 0 : 100)
        return {
            baseAmount: netCashflow,
            userCommission: userComm,
            companyProfit: remainder,
            companySharePct: sharePct,
            comparableSubsetRemainder: remainder,
            totalRemainderIsUnknown: false,
            baseLabel: cfCov.is_partial ? `flujo neto parcial (${cfIncluded}/${totalActive} pedidos fiscales)` : 'flujo neto estimado',
            isReferentialOnly: true,
            warning: cfCov.is_partial
                ? `Subconjunto fiscal parcial (${cfIncluded} de ${totalActive} ventas activas): no representa el flujo total mensual.`
                : null,
        }
    }, [commissionBase, commissionPct, metrics, eligibleInfo, opCov, cfCov])

    const currentBaseAmount = simulationState.baseAmount
    const simulatedUserCommission = simulationState.userCommission
    const simulatedCompanyProfit = simulationState.companyProfit
    const simulatedCompanySharePct = simulationState.companySharePct

    const costBreakdown = useMemo(() => {
        const netSale = Number(metrics.total_sales_net || 0)
        if (netSale <= 0) return { costPct: 0, feesPct: 0, taxesPct: 0, profitPct: 0 }
        const costPct = (Number(metrics.total_product_cost || 0) / netSale) * 100
        const feesPct = ((Number(metrics.total_meli_fees || 0) + Number(metrics.total_shipping_fees || 0)) / netSale) * 100
        const taxesPct = (Number(metrics.total_taxes_fees || 0) / netSale) * 100
        const profitPct = (Number(metrics.total_net_profit || 0) / netSale) * 100
        return {
            costPct: Math.max(0, costPct),
            feesPct: Math.max(0, feesPct),
            taxesPct: Math.max(0, taxesPct),
            profitPct: Math.max(0, profitPct),
        }
    }, [metrics])

    const applyFilters = (overrides = {}) => {
        const newFilters = {
            period,
            from,
            to,
            channel,
            status,
            account_id: accountId,
            search,
            commission_pct: commissionPct,
            commission_base: commissionBase,
            fallback_fee_pct: fallbackFeePct,
            ...overrides,
        }

        router.get('/rentabilidad-comisiones', newFilters, {
            preserveState: true,
            preserveScroll: true,
        })
    }

    const handlePeriodChange = (newPeriod) => {
        setPeriod(newPeriod)
        applyFilters({ period: newPeriod })
    }

    const handleChannelTab = (tabChannel) => {
        setChannel(tabChannel)
        applyFilters({ channel: tabChannel })
    }

    const handleSearchSubmit = (e) => {
        e.preventDefault()
        applyFilters()
    }

    const exportUrl = useMemo(() => {
        const params = new URLSearchParams({
            period,
            from,
            to,
            channel,
            status,
            account_id: accountId,
            search,
            commission_pct: commissionPct,
            commission_base: commissionBase,
            fallback_fee_pct: fallbackFeePct,
        })
        return `/rentabilidad-comisiones/export?${params.toString()}`
    }, [period, from, to, channel, status, accountId, search, commissionPct, commissionBase, fallbackFeePct])

    const renderShippingBadge = (order) => {
        switch (order.shipping_cost_status) {
            case 'confirmed_billing':
                return <StatusPill label="Billing CXD" tone="emerald" />
            case 'reventa_ml_borne_confirmed':
                return <StatusPill label="Envío ML (REVENTA conf.)" tone="emerald" />
            case 'reventa_ml_borne':
                return <StatusPill label="Envío a cargo de ML (REVENTA)" tone="sky" />
            case 'confirmed_api':
                return <StatusPill label="Envío API" tone="emerald" />
            case 'confirmed_payload':
                return <StatusPill label="Envío ML" tone="emerald" />
            case 'confirmed_zero':
                return <StatusPill label="Envío $0 conf." tone="sky" />
            case 'estimated':
                return <StatusPill label="Envío estimado" tone="amber" />
            case 'pending_classification':
                return <StatusPill label="Pend. clasificación" tone="rose" />
            default:
                return <StatusPill label="Envío desconocido" tone="rose" />
        }
    }

    const renderModalityBadge = (order) => {
        if (order.sale_modality === 'reventa') {
            return <StatusPill label="Reventa ML" tone="purple" />
        }
        if (order.sale_modality === 'pending_classification') {
            return <StatusPill label="Pend. clasificación" tone="rose" />
        }
        return <StatusPill label="Convencional" tone="slate" />
    }

    const renderReconciliationBadge = (order) => {
        switch (order.reconciliation_status) {
            case 'platform_reconciled':
                return <StatusPill label="Ledger ML conciliado" tone="emerald" />
            case 'return_pending_physical':
                return <StatusPill label="Dev. pendiente físico" tone="amber" />
            case 'disputed':
                return <StatusPill label="En reclamo / disputa" tone="rose" />
            case 'unclassified_events':
                return <StatusPill label={`Sin clasificar (${order.unclassified_events_count || 0})`} tone="rose" />
            case 'partial':
                return <StatusPill label="Datos parciales" tone="amber" />
            default:
                return <StatusPill label="Ledger pendiente" tone="slate" />
        }
    }

    const renderReturnStatusBadge = (order) => {
        switch (order.return_status) {
            case 'claim_open':
                return <StatusPill label="Reclamo abierto" tone="rose" />
            case 'label_generated':
                return <StatusPill label="Etiqueta generada" tone="amber" />
            case 'in_transit':
                return <StatusPill label="Devolución en tránsito" tone="amber" />
            case 'refunded_pending_physical':
                return <StatusPill label="Reembolsada (sin físico)" tone="amber" />
            case 'delivered_pending_inspection':
                return <StatusPill label="Entregada (pend. revisión)" tone="sky" />
            default:
                return null
        }
    }

    const renderCostBadge = (order) => {
        if (order.cost_status === 'cancelled_with_original_cost') {
            return <StatusPill label="Costo orig. (canc. prov.)" tone="amber" />
        }
        if (order.cost_status === 'confirmed') {
            return order.cost_has_historical_evidence
                ? <StatusPill label="Costo real" tone="emerald" />
                : <StatusPill label="Catálogo actual" tone="sky" />
        }
        if (order.cost_status === 'estimated') {
            return <StatusPill label="Costo estimado" tone="amber" />
        }
        return <StatusPill label="Sin costo" tone="rose" />
    }

    const renderFeeSourceBadge = (order) => {
        if (order.meli_fee_source === 'ml_billing') {
            return <StatusPill label="Com. Billing ML" tone="emerald" />
        }
        if (order.meli_fee_source === 'reventa_included_confirmed') {
            return <StatusPill label="REVENTA (Billing conf.)" tone="emerald" />
        }
        if (order.meli_fee_source === 'reventa_included') {
            return <StatusPill label="Incluida en REVENTA" tone="purple" />
        }
        if (order.meli_fee_source === 'pending_classification') {
            return <StatusPill label="Pend. clasificación" tone="rose" />
        }
        if (order.meli_fee_source === 'order_sale_fee') {
            return <StatusPill label="Com. sale_fee" tone="sky" />
        }
        if (order.meli_fee_source === 'documented_rule') {
            return <StatusPill label="Com. regla doc." tone="sky" />
        }
        if (order.meli_fee_is_hypothesis || order.meli_fee_source === 'hypothesis_15pct') {
            return <StatusPill label="Hipótesis 15% (simulación)" tone="amber" />
        }
        return <StatusPill label="Comisión desc." tone="rose" />
    }

    const renderTaxBadge = (order) => {
        if (order.tax_status === 'real') {
            return <StatusPill label="Real ML" tone="emerald" />
        }
        if (order.tax_status === 'reventa_pending_tax_evidence') {
            return <StatusPill label="Pend. evidencia REVENTA" tone="amber" />
        }
        if (order.tax_status === 'pending_classification') {
            return <StatusPill label="Pend. clasificación" tone="rose" />
        }
        if (order.tax_status === 'estimated_profile' || order.tax_status === 'confirmed_zero_profile') {
            return <StatusPill label="Perfil cuenta" tone="purple" />
        }
        return <StatusPill label="Sin perfil fiscal" tone="rose" />
    }

    return (
        <AppShell>
            <Head title="Rentabilidad Estimada (SYSCOM & Llantas)" />

            <div className="space-y-6 pb-12">
                {error && (
                    <div className="rounded-2xl border border-amber-300 bg-amber-50 p-4 shadow-xs dark:border-amber-800 dark:bg-amber-950/40">
                        <div className="flex items-center gap-2 text-amber-800 dark:text-amber-200">
                            <span className="font-bold text-sm">Aviso de diagnóstico del servidor:</span>
                        </div>
                        <p className="mt-1 text-xs text-amber-700 dark:text-amber-300 font-mono">{error}</p>
                    </div>
                )}

                {deploymentMode?.limited_audit_mode && (
                    <div className="rounded-2xl border border-sky-300/90 bg-sky-50/90 p-4 shadow-2xs dark:border-sky-800/80 dark:bg-sky-950/30">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="rounded-md bg-sky-700 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wider text-white">
                                Despliegue Inicial Limitado · Modo Consulta y Auditoría
                            </span>
                            <span className="text-xs font-semibold text-sky-900 dark:text-sky-200">
                                Protección activa en backend: las operaciones de cierre oficial, importación de reportes MP y reingreso automático a inventario están bloqueadas por defecto.
                            </span>
                        </div>
                        <p className="mt-1.5 text-xs text-sky-800/90 dark:text-sky-300/90">
                            Disponibles: consulta de rentabilidad, auditoría de calidad de datos, simulador referencial de comisiones, exportación CSV y gestión controlada de expedientes de devolución (sin afectar inventario ni pagos oficiales).
                        </p>
                    </div>
                )}

                {/* AVISO DE MODO ESTIMADO */}
                <div className="rounded-2xl border border-amber-300/90 bg-amber-50/90 p-4 shadow-2xs dark:border-amber-800/80 dark:bg-amber-950/30">
                    <div className="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-center gap-2">
                            <span className="rounded-md bg-amber-600 px-2 py-0.5 text-[11px] font-bold uppercase tracking-wider text-white">
                                Utilidad Estimada · Sin Conciliación Completa
                            </span>
                            <span className="text-xs font-semibold text-amber-900 dark:text-amber-200">
                                Este tablero muestra cifras estimadas de referencia y no habilita cierres ni pagos de comisiones.
                            </span>
                        </div>
                    </div>
                    <p className="mt-1.5 text-xs text-amber-800/90 dark:text-amber-300/90">
                        Las órdenes canceladas o devueltas se muestran como <strong>pendientes de cálculo financiero definitivo</strong> (no equivalen a pérdida $0). Las retenciones fiscales (IVA/ISR) impactan el flujo depositado por Mercado Libre, pero se separan de la utilidad operativa estimada porque son impuestos acreditables.
                    </p>
                </div>

                {/* ENCABEZADO EJECUTIVO */}
                <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between print:block">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-2xl font-black tracking-tight text-slate-900 dark:text-white sm:text-3xl">
                                Rentabilidad Estimada y Simulador Referencial
                            </h1>
                            <span className="rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">
                                SYSCOM & Llantas
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-slate-600 dark:text-neutral-400">
                            Cálculo transparente de margen estimado de <strong>SYSCOM</strong> y <strong>Llantas</strong> con trazabilidad de calidad de datos, prorrateo de envíos compartidos y perfil fiscal por cuenta. El catálogo de belleza queda excluido por defecto.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2.5 print:hidden">
                        <a
                            href={exportUrl}
                            className="inline-flex items-center gap-2 rounded-xl border border-slate-300 bg-white px-4 py-2 text-xs font-semibold text-slate-700 shadow-2xs hover:bg-slate-50 dark:border-neutral-700 dark:bg-neutral-800 dark:text-slate-200 dark:hover:bg-neutral-700"
                        >
                            Exportar CSV (Estimado)
                        </a>

                        <button
                            type="button"
                            onClick={() => window.print()}
                            className="inline-flex items-center gap-2 rounded-xl bg-slate-900 px-4 py-2 text-xs font-semibold text-white shadow-2xs hover:bg-slate-800 dark:bg-white dark:text-slate-900 dark:hover:bg-slate-100"
                        >
                            Imprimir / Guardar PDF
                        </button>
                    </div>
                </div>

                {/* FILTROS Y CONTROLES */}
                <div className="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900 print:hidden">
                    <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <span className="mr-1 text-xs font-semibold text-slate-500 dark:text-neutral-400">Periodo:</span>
                            {[
                                { key: 'hoy', label: 'Hoy' },
                                { key: 'esta_semana', label: 'Esta Semana' },
                                { key: 'este_mes', label: 'Este Mes' },
                                { key: 'mes_pasado', label: 'Mes Pasado' },
                                { key: 'ultimos_30', label: 'Últimos 30 días' },
                                { key: 'anio_actual', label: 'Año en Curso' },
                                { key: 'custom', label: 'Personalizado' },
                            ].map((btn) => (
                                <button
                                    key={btn.key}
                                    type="button"
                                    onClick={() => handlePeriodChange(btn.key)}
                                    className={`rounded-lg px-3 py-1.5 text-xs font-medium transition ${
                                        period === btn.key
                                            ? 'bg-indigo-600 text-white shadow-2xs'
                                            : 'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-neutral-800 dark:text-neutral-300 dark:hover:bg-neutral-700'
                                    }`}
                                >
                                    {btn.label}
                                </button>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center gap-2.5">
                            {/* Filtro Cuenta ML */}
                            <select
                                value={accountId}
                                onChange={(e) => {
                                    setAccountId(e.target.value)
                                    applyFilters({ account_id: e.target.value })
                                }}
                                aria-label="Cuenta de Mercado Libre"
                                className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-700 focus:border-indigo-500 focus:outline-hidden dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                            >
                                <option value="all">Todas las cuentas ML</option>
                                {(accounts || []).map((acc) => (
                                    <option key={acc.id} value={String(acc.id)}>
                                        {acc.nickname}{acc.has_tax_profile ? '' : ' (Sin perfil fiscal)'}
                                    </option>
                                ))}
                            </select>

                            {/* Filtro estado */}
                            <select
                                value={status}
                                onChange={(e) => {
                                    setStatus(e.target.value)
                                    applyFilters({ status: e.target.value })
                                }}
                                className="rounded-xl border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-700 focus:border-indigo-500 focus:outline-hidden dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                            >
                                <option value="all">Todas las órdenes</option>
                                <option value="ok">Solo Activas / Entregadas</option>
                                <option value="cancelled_returned">Solo Canceladas / Devueltas</option>
                            </select>

                            {/* Búsqueda rápida */}
                            <form onSubmit={handleSearchSubmit} className="relative flex items-center">
                                <input
                                    type="text"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Buscar venta/pack, orden, envío, SKU, folio..."
                                    className="w-56 rounded-xl border border-slate-200 bg-slate-50 py-1.5 pr-8 pl-3 text-xs text-slate-800 placeholder-slate-400 focus:border-indigo-500 focus:bg-white focus:outline-hidden dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200 sm:w-64"
                                />
                                {search && (
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setSearch('')
                                            applyFilters({ search: '' })
                                        }}
                                        className="absolute right-2 text-slate-400 hover:text-slate-600 dark:hover:text-neutral-200"
                                    >
                                        ✕
                                    </button>
                                )}
                            </form>
                        </div>
                    </div>

                    {period === 'custom' && (
                        <div className="mt-3 flex flex-wrap items-center gap-3 border-t border-slate-100 pt-3 dark:border-neutral-800">
                            <div className="flex items-center gap-2">
                                <label className="text-xs text-slate-500 dark:text-neutral-400">Desde:</label>
                                <input
                                    type="date"
                                    value={from}
                                    onChange={(e) => setFrom(e.target.value)}
                                    className="rounded-lg border border-slate-200 px-2.5 py-1 text-xs dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <label className="text-xs text-slate-500 dark:text-neutral-400">Hasta:</label>
                                <input
                                    type="date"
                                    value={to}
                                    onChange={(e) => setTo(e.target.value)}
                                    className="rounded-lg border border-slate-200 px-2.5 py-1 text-xs dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-200"
                                />
                            </div>
                            <button
                                type="button"
                                onClick={() => applyFilters()}
                                className="rounded-lg bg-indigo-600 px-3 py-1 text-xs font-semibold text-white hover:bg-indigo-700"
                            >
                                Aplicar Fechas
                            </button>
                        </div>
                    )}
                </div>

                {/* PESTAÑAS DE CANAL */}
                <div className="flex flex-wrap items-center justify-between border-b border-slate-200 dark:border-neutral-800 print:hidden">
                    <div className="flex items-center">
                        {[
                            { key: 'all', label: 'SYSCOM y Llantas (Ambos)', count: metrics.channel_counts?.all ?? metrics.total_orders_count },
                            { key: 'syscom', label: 'Solo SYSCOM', count: metrics.channel_counts?.syscom ?? metrics.syscom?.total_orders ?? 0 },
                            { key: 'llantas', label: 'Solo Llantas', count: metrics.channel_counts?.llantas ?? metrics.llantas?.total_orders ?? 0 },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => handleChannelTab(tab.key)}
                                className={`flex items-center gap-2 border-b-2 px-5 py-3 text-sm font-semibold transition ${
                                    channel === tab.key
                                        ? 'border-indigo-600 text-indigo-600 dark:border-indigo-400 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:border-slate-300 hover:text-slate-800 dark:text-neutral-400 dark:hover:text-neutral-200'
                                }`}
                            >
                                <span>{tab.label}</span>
                                <span className="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-neutral-800 dark:text-neutral-400">
                                    {tab.count}
                                </span>
                            </button>
                        ))}
                    </div>

                    {(metrics.channel_counts?.otro ?? 0) > 0 && (
                        <div className="hidden pb-2 text-xs text-slate-400 md:block dark:text-neutral-500">
                            <span className="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-2.5 py-1 text-[11px] font-medium text-slate-500 dark:bg-neutral-800 dark:text-neutral-400">
                                <span className="h-1.5 w-1.5 rounded-full bg-slate-400" />
                                {metrics.channel_counts.otro} pedidos de belleza excluidos
                            </span>
                        </div>
                    )}
                </div>

                {/* INDICADORES DE CALIDAD DE DATOS */}
                <div className="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-neutral-300">
                            Calidad de Datos y Estado de Conciliación
                        </h3>
                        <span className="text-[11px] text-slate-500 dark:text-neutral-400">
                            Sin snapshot histórico de costo: <strong>{dq.missing_historical_cost_snapshot_count ?? 0}</strong> órdenes
                        </span>
                    </div>
                    <div className="mt-3 grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-5">
                        <div className="rounded-xl border border-slate-200/80 bg-slate-50/70 p-3 dark:border-neutral-800 dark:bg-neutral-800/40">
                            <p className="text-[11px] font-semibold text-slate-500 dark:text-neutral-400">Costo Adquisición</p>
                            <p className="mt-1 text-xs text-slate-800 dark:text-neutral-200">
                                <strong className="text-emerald-700 dark:text-emerald-400">{dq.cost_confirmed_count ?? 0}</strong> conf. ·{' '}
                                <strong className="text-amber-700 dark:text-amber-400">{dq.cost_estimated_count ?? 0}</strong> est. ·{' '}
                                <strong className="text-rose-700 dark:text-rose-400">{dq.cost_unknown_count ?? 0}</strong> desc.
                            </p>
                        </div>
                        <div className="rounded-xl border border-slate-200/80 bg-slate-50/70 p-3 dark:border-neutral-800 dark:bg-neutral-800/40">
                            <p className="text-[11px] font-semibold text-slate-500 dark:text-neutral-400">Costo de Envío</p>
                            <p className="mt-1 text-xs text-slate-800 dark:text-neutral-200">
                                <strong className="text-emerald-700 dark:text-emerald-400">{dq.shipping_confirmed_count ?? 0}</strong> conf. ·{' '}
                                <strong className="text-amber-700 dark:text-amber-400">{dq.shipping_estimated_count ?? 0}</strong> est. ·{' '}
                                <strong className="text-rose-700 dark:text-rose-400">{dq.shipping_unknown_count ?? 0}</strong> desc.
                            </p>
                        </div>
                        <div className="rounded-xl border border-slate-200/80 bg-slate-50/70 p-3 dark:border-neutral-800 dark:bg-neutral-800/40">
                            <p className="text-[11px] font-semibold text-slate-500 dark:text-neutral-400">Retenciones Fiscales</p>
                            <p className="mt-1 text-xs text-slate-800 dark:text-neutral-200">
                                <strong className="text-emerald-700 dark:text-emerald-400">{dq.taxes_real_count ?? 0}</strong> reales ·{' '}
                                <strong className="text-purple-700 dark:text-purple-400">{dq.taxes_estimated_count ?? 0}</strong> perfil ·{' '}
                                <strong className="text-rose-700 dark:text-rose-400">{dq.taxes_unknown_count ?? 0}</strong> sin perfil
                            </p>
                        </div>
                        <div className="rounded-xl border border-amber-200/80 bg-amber-50/60 p-3 dark:border-amber-900/50 dark:bg-amber-950/20">
                            <p className="text-[11px] font-semibold text-amber-800 dark:text-amber-300">Pendientes Conciliar</p>
                            <p className="mt-1 text-sm font-black text-amber-900 dark:text-amber-200">
                                {dq.pending_reconciliation_count ?? 0} órdenes
                            </p>
                        </div>
                        <div className="rounded-xl border border-rose-200/80 bg-rose-50/60 p-3 dark:border-rose-900/50 dark:bg-rose-950/20">
                            <p className="text-[11px] font-semibold text-rose-800 dark:text-rose-300">Devoluciones Pendientes</p>
                            <p className="mt-1 text-sm font-black text-rose-900 dark:text-rose-200">
                                {dq.cancelled_returned_pending_count ?? 0} (sin pérdida final)
                            </p>
                        </div>
                    </div>
                </div>

                {/* TARJETAS DE KPIS ESTIMADOS */}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
                    <StatCard
                        title="Venta Neta Activa"
                        value={formatMoney(metrics.total_sales_net)}
                        subtitle={
                            Number(metrics.cancelled_returned_count || 0) > 0
                                ? `${metrics.delivered_orders_count} activas · ${metrics.cancelled_returned_count} dev./canc. pendientes (${formatMoney(metrics.total_returns_amount)})`
                                : `${metrics.delivered_orders_count} órdenes activas (Bruta: ${formatMoney(metrics.total_sales_gross)})`
                        }
                        badge="Ingreso Base"
                        badgeColor="bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-300"
                    />

                    <StatCard
                        title="Comisión + Envíos ML"
                        value={`-${formatMoney(Number(metrics.total_meli_fees || 0) + Number(metrics.total_shipping_fees || 0))}`}
                        subtitle={`Venta: ${formatMoney(metrics.total_meli_fees)} | Envío: ${formatMoney(metrics.total_shipping_fees)}`}
                        badge="Gasto Plataforma"
                        badgeColor="bg-yellow-100 text-yellow-800 dark:bg-yellow-950 dark:text-yellow-300"
                    />

                    <StatCard
                        title="Retenciones ML (Flujo)"
                        value={`-${formatMoney(metrics.total_taxes_fees)}`}
                        subtitle={`IVA: ${formatMoney(metrics.total_iva_fees)} | ISR: ${formatMoney(metrics.total_isr_fees)} (Acreditable SAT)`}
                        badge="Flujo · No Gasto"
                        badgeColor="bg-purple-100 text-purple-800 dark:bg-purple-950 dark:text-purple-300"
                        accentBorder="border-purple-200/80 dark:border-purple-900/60"
                    />

                    <StatCard
                        title="Costo de Compra"
                        value={`-${formatMoney(metrics.total_product_cost)}`}
                        subtitle={`${formatPercent(costBreakdown.costPct)} de venta activa · ${dq.cost_unknown_count ?? 0} sin costo`}
                        badge="Syscom / Llantas"
                        badgeColor="bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300"
                    />

                    <StatCard
                        title="Utilidad Operativa Est."
                        value={formatMoney(metrics.total_operating_profit_estimated)}
                        subtitle={`Cobertura: ${opCov.included_count ?? metrics.delivered_orders_count}/${opCov.total_active_count ?? metrics.delivered_orders_count} (${formatPercent(opCov.orders_coverage_pct ?? 100)}) · Margen: ${formatPercent(metrics.operating_margin_pct)}`}
                        badge={opCov.is_partial ? 'Parcial' : 'Económica Est.'}
                        badgeColor="bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300"
                        accentBorder="border-sky-200/80 dark:border-sky-900/60"
                    />

                    <StatCard
                        title={cfCov.is_partial ? 'Flujo Neto (Subconjunto Fiscal)' : 'Flujo Neto Estimado'}
                        value={formatMoney(metrics.total_net_profit)}
                        subtitle={
                            cfCov.is_partial
                                ? `Solo ${cfCov.included_count}/${cfCov.total_active_count} pedidos con retenciones (${formatPercent(cfCov.orders_coverage_pct)}) · Ut. Op. subconj.: ${formatMoney(cfCov.operating_profit_subset)}`
                                : `Tras retenciones ML · Margen: ${formatPercent(metrics.profit_margin_pct)} (Sin conciliar)`
                        }
                        badge={cfCov.is_partial ? 'Subconjunto Parcial' : 'Estimado'}
                        badgeColor={cfCov.is_partial ? 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'}
                        isHighlight={true}
                        highlightBg="bg-linear-to-br from-emerald-500/10 via-emerald-500/5 to-white dark:from-emerald-950/40 dark:via-emerald-900/10 dark:bg-neutral-900 border-emerald-500/50"
                    />
                </div>

                {/* INTEGRIDAD FINANCIERA: CUADRE OPERATIVO, COBERTURA FISCAL Y DESGLOSE VERIFICADO VS ESTIMADO (PASO 5.8.1) */}
                <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
                    <div className="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="text-sm font-bold text-slate-900 dark:text-white">
                                Cuadre Operativo y Cobertura Fiscal
                            </h3>
                            <span className="rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-600 dark:bg-neutral-800 dark:text-neutral-300">
                                Universo calculable vs subconjunto fiscal
                            </span>
                        </div>

                        <div className="mt-3 space-y-2 text-xs text-slate-600 dark:text-neutral-300">
                            <div className="flex items-center justify-between">
                                <span>Utilidad Operativa ({opCov.included_count ?? 0}/{opCov.total_active_count ?? 0} activas · {formatPercent(opCov.sales_coverage_pct ?? 100)} en ventas)</span>
                                <strong className="text-slate-900 dark:text-white">{formatMoney(metrics.total_operating_profit_estimated)}</strong>
                            </div>
                            {opRec.evaluation_status === 'not_evaluable' ? (
                                <div className="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-[11px] text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                                    <strong>Cuadre no evaluable:</strong> ninguna de las {opRec.active_orders_count} venta(s) activa(s) tiene utilidad operativa calculable.
                                </div>
                            ) : opRec.has_bridge_difference && (
                                <div className="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-[11px] text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                                    <strong>Puente de cuadre ({formatMoney(opRec.bridge_amount)}):</strong> {opRec.excluded_orders_count} orden(es) activa(s) ({formatMoney(opRec.excluded_sales_net)} en ventas) incluidas en totales brutos pero excluidas de utilidad operativa por bloqueo/datos incompletos. El detalle auditable por pedido está disponible en el CSV exportado.
                                </div>
                            )}
                            <div className="border-t border-slate-100 pt-2 dark:border-neutral-800">
                                <div className="flex items-center justify-between">
                                    <span>Utilidad Operativa del subconjunto fiscal ({cfCov.included_count ?? 0} pedidos)</span>
                                    <strong className="text-slate-900 dark:text-white">{formatMoney(cfCov.operating_profit_subset)}</strong>
                                </div>
                                <div className="mt-1 flex items-center justify-between">
                                    <span>Retenciones del mismo subconjunto (IVA {formatMoney(cfCov.iva_subset)} + ISR {formatMoney(cfCov.isr_subset)})</span>
                                    <strong className="text-purple-700 dark:text-purple-300">-{formatMoney(cfCov.taxes_subset)}</strong>
                                </div>
                                <div className="mt-1 flex items-center justify-between">
                                    <span>Flujo Neto del subconjunto calculable ({formatPercent(cfCov.orders_coverage_pct ?? 100)} pedidos · {formatPercent(cfCov.sales_coverage_pct ?? 100)} ventas)</span>
                                    <strong className="text-emerald-700 dark:text-emerald-300">{formatMoney(cfCov.net_cashflow_subset)}</strong>
                                </div>
                            </div>
                            {cfCov.warning && (
                                <div className="rounded-lg border border-amber-200 bg-amber-50/70 px-3 py-2 text-[11px] text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                                    {cfCov.warning}
                                </div>
                            )}
                        </div>
                    </div>

                    <div className="rounded-2xl border border-slate-200/90 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between gap-2">
                            <h3 className="text-sm font-bold text-slate-900 dark:text-white">
                                Ganancias Verificadas vs Estimadas y Base Elegible
                            </h3>
                            <span className="rounded-md bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-700 dark:bg-sky-950 dark:text-sky-300">
                                Conjuntos disjuntos (sin doble conteo)
                            </span>
                        </div>

                        <div className="mt-3 grid grid-cols-2 gap-2 text-xs">
                            <div className="rounded-xl bg-emerald-50/70 p-2.5 dark:bg-emerald-950/25">
                                <span className="text-[11px] text-emerald-700 dark:text-emerald-300">Respaldada por cargos reales</span>
                                <p className="mt-0.5 text-sm font-black text-emerald-900 dark:text-emerald-200">
                                    {formatMoney(profitBreakdown.operating_profit_verified?.amount ?? 0)}
                                </p>
                                <span className="text-[11px] text-emerald-700/80 dark:text-emerald-400">
                                    {profitBreakdown.operating_profit_verified?.orders_count ?? 0} órdenes verificadas
                                </span>
                            </div>
                            <div className="rounded-xl bg-sky-50/70 p-2.5 dark:bg-sky-950/25">
                                <span className="text-[11px] text-sky-700 dark:text-sky-300">Solo estimada (sin evidencia completa)</span>
                                <p className="mt-0.5 text-sm font-black text-sky-900 dark:text-sky-200">
                                    {formatMoney(profitBreakdown.operating_profit_estimated_only?.amount ?? 0)}
                                </p>
                                <span className="text-[11px] text-sky-700/80 dark:text-sky-400">
                                    {profitBreakdown.operating_profit_estimated_only?.orders_count ?? 0} órdenes estimadas
                                </span>
                            </div>
                            <div className="rounded-xl bg-rose-50/70 p-2.5 dark:bg-rose-950/25">
                                <span className="text-[11px] text-rose-700 dark:text-rose-300">Pérdidas confirmadas / estimadas</span>
                                <p className="mt-0.5 text-sm font-black text-rose-900 dark:text-rose-200">
                                    -{formatMoney(profitBreakdown.confirmed_losses?.amount ?? 0)} / -{formatMoney(profitBreakdown.estimated_losses?.amount ?? 0)}
                                </p>
                                <span className="text-[11px] text-rose-700/80 dark:text-rose-400">
                                    {profitBreakdown.returns_pending_determination?.orders_count ?? 0} dev./canc. pendientes ({formatMoney(profitBreakdown.returns_pending_determination?.gross_amount ?? 0)})
                                </span>
                            </div>
                            <div className="rounded-xl bg-indigo-50/70 p-2.5 dark:bg-indigo-950/25">
                                <span className="text-[11px] text-indigo-700 dark:text-indigo-300">Base económica neta verificada</span>
                                <p className="mt-0.5 text-sm font-black text-indigo-900 dark:text-indigo-200">
                                    {formatMoney(econBase.net_verified_economic_base ?? null)}
                                </p>
                                <span className="text-[11px] text-indigo-700/80 dark:text-indigo-400">
                                    +{formatMoney(econBase.verified_positive_profit ?? 0)} − {formatMoney(econBase.verified_active_losses ?? 0)} act. − {formatMoney(econBase.returns_definitive_losses ?? 0)} dev.
                                </span>
                            </div>
                        </div>
                        <div className="mt-2 space-y-1 text-[11px] text-slate-500 dark:text-neutral-400">
                            <div>
                                Devoluciones y cancelaciones disjuntas ({retClass.total_cancelled_or_returned_count ?? 0}): {retClass.administrative_split_pack_linked?.orders_count ?? 0} división admin. vinculada · {retClass.administrative_split_pack_pending_link?.orders_count ?? 0} división pend. vinculación · {retClass.cancellations_without_confirmed_purchase?.orders_count ?? 0} canc. sin compra comprobada · {retClass.pending_physical_recovery?.orders_count ?? 0} devolución física pend. · {retClass.pending_financial_resolution?.orders_count ?? 0} pend. financiera · {retClass.cancellations_without_proven_loss?.orders_count ?? 0} canc. sin pérdida · {retClass.resolved_with_definitive_loss?.orders_count ?? 0} pérdida confirmada · {retClass.resolved_without_loss?.orders_count ?? 0} res. sin pérdida.
                            </div>
                            {(profitBreakdown.split_pack_summary?.rejected_relations_count ?? 0) > 0 && (
                                <div className="text-amber-700 dark:text-amber-400">
                                    Relaciones de división rechazadas ({profitBreakdown.split_pack_summary.rejected_relations_count}): {(profitBreakdown.split_pack_summary.rejected_relations || []).map((r) => `${r.original_order_id || 'sin_id'} (${r.reason})`).join(' · ')}
                                </div>
                            )}
                        </div>
                    </div>
                </div>

                {/* SIMULADOR REFERENCIAL DE COMISIONES */}
                <div className="rounded-3xl border-2 border-indigo-500/30 bg-gradient-to-b from-indigo-500/5 via-white to-white p-6 shadow-sm dark:from-indigo-950/20 dark:via-neutral-900 dark:to-neutral-900">
                    <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <span className="rounded-lg bg-indigo-600 px-2.5 py-1 text-xs font-bold text-white uppercase tracking-wider">
                                    {simulationState.isReferentialOnly ? 'Simulador Referencial · Solo Estimación' : 'Simulador · Base Elegible'}
                                </span>
                                <h2 className="text-xl font-black text-slate-900 dark:text-white">
                                    Simulador de Comisiones (Cierres y Pagos Deshabilitados)
                                </h2>
                            </div>
                            <p className="mt-1 text-xs text-slate-600 dark:text-neutral-400">
                                Herramienta exploratoria. No fija porcentaje oficial ni autoriza pagos. El remanente se calcula sobre la utilidad del mismo universo de pedidos sin ocultar pérdidas.
                            </p>
                        </div>

                        <div className="flex flex-wrap items-center rounded-xl bg-slate-100 p-1 dark:bg-neutral-800">
                            <button
                                type="button"
                                onClick={() => setCommissionBase('operating_profit')}
                                className={`rounded-lg px-3 py-1.5 text-xs font-bold transition ${
                                    commissionBase === 'operating_profit'
                                        ? 'bg-indigo-600 text-white shadow-2xs'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-neutral-400 dark:hover:text-white'
                                }`}
                            >
                                Sobre Utilidad Operativa
                            </button>
                            <button
                                type="button"
                                onClick={() => setCommissionBase('profit')}
                                className={`rounded-lg px-3 py-1.5 text-xs font-bold transition ${
                                    commissionBase === 'profit'
                                        ? 'bg-indigo-600 text-white shadow-2xs'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-neutral-400 dark:hover:text-white'
                                }`}
                            >
                                Sobre Flujo Neto Estimado
                            </button>
                            <button
                                type="button"
                                onClick={() => setCommissionBase('sales')}
                                className={`rounded-lg px-3 py-1.5 text-xs font-bold transition ${
                                    commissionBase === 'sales'
                                        ? 'bg-indigo-600 text-white shadow-2xs'
                                        : 'text-slate-600 hover:text-slate-900 dark:text-neutral-400 dark:hover:text-white'
                                }`}
                            >
                                Sobre Ventas Netas
                            </button>
                        </div>
                    </div>

                    {simulationState.warning && (
                        <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50/80 px-3.5 py-2 text-xs text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/30 dark:text-amber-200">
                            {simulationState.warning}
                        </div>
                    )}

                    <div className="mt-6 grid grid-cols-1 gap-6 lg:grid-cols-12">
                        <div className="space-y-4 lg:col-span-6">
                            <div className="flex items-center justify-between">
                                <label className="text-sm font-bold text-slate-800 dark:text-neutral-200">
                                    Porcentaje Simulado: <span className="text-lg text-indigo-600 dark:text-indigo-400">{commissionPct}%</span>
                                </label>
                                <span className="text-xs text-slate-500 dark:text-neutral-400">
                                    Base estimada: <strong className="text-slate-800 dark:text-white">{formatMoney(currentBaseAmount)}</strong>
                                </span>
                            </div>

                            <input
                                type="range"
                                min="1"
                                max="30"
                                step="0.5"
                                value={commissionPct}
                                onChange={(e) => setCommissionPct(parseFloat(e.target.value))}
                                className="h-2.5 w-full cursor-pointer appearance-none rounded-lg bg-indigo-200 accent-indigo-600 dark:bg-neutral-700"
                            />

                            <div className="flex flex-wrap items-center gap-2">
                                {[3, 5, 8, 10, 12, 15, 20].map((rate) => (
                                    <button
                                        key={rate}
                                        type="button"
                                        onClick={() => setCommissionPct(rate)}
                                        className={`rounded-lg px-3 py-1 text-xs font-semibold transition ${
                                            commissionPct === rate
                                                ? 'bg-indigo-600 text-white shadow-xs'
                                                : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50 dark:bg-neutral-800 dark:border-neutral-700 dark:text-neutral-300'
                                        }`}
                                    >
                                        {rate}%
                                    </button>
                                ))}
                            </div>
                        </div>

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:col-span-6">
                            <div className="rounded-2xl border border-indigo-200 bg-indigo-50/70 p-4 dark:border-indigo-900/60 dark:bg-indigo-950/30">
                                <span className="text-xs font-bold uppercase tracking-wider text-indigo-700 dark:text-indigo-400">
                                    Comisión Simulada ({commissionPct}%)
                                </span>
                                <p className="mt-2 text-2xl font-black text-indigo-950 dark:text-indigo-200 sm:text-3xl">
                                    {formatMoney(simulatedUserCommission)}
                                </p>
                                <p className="mt-1 text-xs text-indigo-700/80 dark:text-indigo-400/80">
                                    Referencia sobre {simulationState.baseLabel}
                                </p>
                            </div>

                            <div className="rounded-2xl border border-emerald-200 bg-emerald-50/70 p-4 dark:border-emerald-900/60 dark:bg-emerald-950/30">
                                <span className="text-xs font-bold uppercase tracking-wider text-emerald-800 dark:text-emerald-400">
                                    Remanente Estimado ({formatPercent(simulatedCompanySharePct)})
                                </span>
                                <p className="mt-2 text-2xl font-black text-emerald-950 dark:text-emerald-200 sm:text-3xl">
                                    {formatMoney(simulatedCompanyProfit)}
                                </p>
                                <p className="mt-1 text-xs text-emerald-700/80 dark:text-emerald-400/80">
                                    Sujeto a conciliación final y devoluciones
                                </p>
                            </div>
                        </div>
                    </div>
                </div>

                {/* TABLA AUDITABLE DETALLADA DE PEDIDOS */}
                <div className="rounded-2xl border border-slate-200/90 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h3 className="text-base font-bold text-slate-900 dark:text-white">
                                Auditoría Detallada de Órdenes ({orders.total} órdenes encontradas)
                            </h3>
                            <p className="text-xs text-slate-500 dark:text-neutral-400">
                                Desglose transparente por orden con origen de costo, estado de envío, perfil fiscal y estado de conciliación.
                            </p>
                        </div>

                        <div className="text-xs text-slate-500 dark:text-neutral-400">
                            Página {orders.current_page} de {orders.last_page}
                        </div>
                    </div>

                    <div className="mt-4 overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead>
                                <tr className="border-b border-slate-200 bg-slate-50 font-semibold text-slate-600 dark:border-neutral-800 dark:bg-neutral-800/40 dark:text-neutral-300">
                                    <th className="py-3 px-3">Orden / Cuenta ML</th>
                                    <th className="py-3 px-3">Canal</th>
                                    <th className="py-3 px-3">Producto / SKU</th>
                                    <th className="py-3 px-3">Estado</th>
                                    <th className="py-3 px-3 text-right">Venta Bruta</th>
                                    <th className="py-3 px-3 text-right">Cargo Venta + Envío</th>
                                    <th className="py-3 px-3 text-right">Retenciones ML</th>
                                    <th className="py-3 px-3 text-right">Costo Compra</th>
                                    <th className="py-3 px-3 text-right">Utilidad Op. Est.</th>
                                    <th className="py-3 px-3 text-right font-bold text-slate-900 dark:text-white">Flujo Neto Est.</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-neutral-800">
                                {(!orders.data || orders.data.length === 0) && (
                                    <tr>
                                        <td colSpan={10} className="py-12 text-center text-slate-500 dark:text-neutral-400">
                                            Sin órdenes de SYSCOM ni Llantas en este periodo y filtro.
                                        </td>
                                    </tr>
                                )}
                                {(orders.data || []).map((order) => {
                                    const isCancelled = order.is_cancelled_or_returned
                                    const packOrDisplayId = order.pack_id || order.display_id
                                    const hasDistinctPack = packOrDisplayId && String(packOrDisplayId) !== String(order.order_id)
                                    return (
                                        <tr
                                            key={order.id}
                                            className={`transition hover:bg-slate-50/80 dark:hover:bg-neutral-800/40 ${
                                                isCancelled ? 'bg-rose-50/30 dark:bg-rose-950/10' : ''
                                            }`}
                                        >
                                            <td className="py-3 px-3">
                                                <p className="font-bold text-slate-900 dark:text-white">#{order.order_id}</p>
                                                {order.account_nickname && (
                                                    <p className="text-[10px] font-semibold text-slate-600 dark:text-neutral-300">
                                                        {order.account_nickname}
                                                    </p>
                                                )}
                                                {hasDistinctPack && (
                                                    <p className="text-[10px] font-semibold text-indigo-600 dark:text-indigo-400">
                                                        Pack: #{packOrDisplayId}
                                                    </p>
                                                )}
                                                {order.shipping_id && (
                                                    <p className="text-[10px] font-mono text-slate-400 dark:text-neutral-500">
                                                        Envío: #{order.shipping_id}
                                                    </p>
                                                )}
                                                <p className="text-[11px] text-slate-500 dark:text-neutral-400">{order.created_at}</p>
                                            </td>

                                            <td className="py-3 px-3">
                                                <span className={`inline-flex items-center rounded-md px-2 py-0.5 text-[11px] font-bold ${
                                                    order.channel === 'syscom'
                                                        ? 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                                                        : order.channel === 'llantas'
                                                        ? 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-300'
                                                        : 'bg-slate-100 text-slate-700 dark:bg-neutral-800 dark:text-neutral-300'
                                                }`}>
                                                    {order.channel_label}
                                                </span>
                                                {order.syscom_order_folio && (
                                                    <p className="mt-0.5 text-[10px] font-mono text-slate-500">
                                                        Folio: {order.syscom_order_folio}
                                                    </p>
                                                )}
                                            </td>

                                            <td className="py-3 px-3 max-w-xs">
                                                <p className="truncate font-medium text-slate-800 dark:text-neutral-200" title={order.title}>
                                                    {order.title}
                                                </p>
                                                <p className="text-[11px] text-slate-500 dark:text-neutral-400 font-mono">
                                                    SKU: {order.sku} · Cant: {order.quantity}
                                                    {Number(order.physical_units || 0) > Number(order.quantity || 0) && (
                                                        <span> ({order.physical_units} pzas)</span>
                                                    )}
                                                </p>
                                                <div className="mt-1 flex flex-wrap gap-1">
                                                    {renderModalityBadge(order)}
                                                </div>
                                            </td>

                                            <td className="py-3 px-3 space-y-1">
                                                {isCancelled ? (
                                                    <div className="space-y-1">
                                                        {order.economic_cancellation_type === 'administrative_split_pack_linked' ? (
                                                            <StatusPill label="División admin. (vinculada)" tone="slate" />
                                                        ) : order.economic_cancellation_type === 'administrative_split_pack_pending_link' ? (
                                                            <StatusPill label="División pend. vinculación" tone="amber" />
                                                        ) : order.economic_cancellation_type === 'cancellation_without_confirmed_purchase' ? (
                                                            <StatusPill label="Canc. sin compra comprobada" tone="amber" />
                                                        ) : order.economic_cancellation_type === 'physical_return_pending' ? (
                                                            <StatusPill label="Devolución física pendiente" tone="rose" />
                                                        ) : (
                                                            <StatusPill label="Cancelada / Devuelta" tone="rose" />
                                                        )}
                                                        {renderReturnStatusBadge(order)}
                                                        <div>{renderReconciliationBadge(order)}</div>
                                                        {order.has_cross_month_adjustments && (
                                                            <div><StatusPill label="Ajuste otro mes" tone="purple" /></div>
                                                        )}
                                                        {order.cancellation_reason && (
                                                            <p className="text-[10px] text-rose-600 dark:text-rose-400">
                                                                {order.cancellation_reason}
                                                            </p>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <div className="space-y-1">
                                                        <StatusPill label={order.shipping_status !== '—' ? order.shipping_status : 'Activa'} tone="emerald" />
                                                        {order.split_pack_role === 'successor_linked' && (
                                                            <div><StatusPill label="Sucesora división" tone="blue" /></div>
                                                        )}
                                                        {order.split_pack_possible_duplicate_purchase && (
                                                            <div><StatusPill label="Posible compra duplicada" tone="amber" /></div>
                                                        )}
                                                        {renderReturnStatusBadge(order)}
                                                        <div>{renderReconciliationBadge(order)}</div>
                                                        {order.has_cross_month_adjustments && (
                                                            <div><StatusPill label="Ajuste otro mes" tone="purple" /></div>
                                                        )}
                                                    </div>
                                                )}
                                            </td>

                                            <td className={`py-3 px-3 text-right font-medium ${isCancelled ? 'line-through text-slate-400' : 'text-slate-800 dark:text-neutral-200'}`}>
                                                <div>{formatMoney(order.seller_revenue ?? order.gross_sale)}</div>
                                                {order.sale_modality === 'reventa' && (
                                                    <div className="text-[10px] font-normal text-slate-500 dark:text-neutral-400 space-y-0.5 mt-0.5">
                                                        <div>Ingreso vendedor</div>
                                                        {order.listing_price !== null && order.listing_price !== undefined && (
                                                            <div>Pub: {formatMoney(order.listing_price)}</div>
                                                        )}
                                                        {order.buyer_paid_amount !== null && order.buyer_paid_amount !== undefined && (
                                                            <div>Comp: {formatMoney(order.buyer_paid_amount)}</div>
                                                        )}
                                                    </div>
                                                )}
                                            </td>

                                            <td className="py-3 px-3 text-right text-slate-600 dark:text-neutral-400">
                                                <div className="space-y-0.5">
                                                    {order.commission_original !== null ? (
                                                        <p className="text-[10px] text-slate-500">
                                                            Com: -{formatMoney(order.commission_original)}
                                                            {order.commission_bonus > 0 && ` / +${formatMoney(order.commission_bonus)}`}
                                                            {' '}→ <strong>{formatMoney(order.commission_net)}</strong>
                                                        </p>
                                                    ) : (
                                                        <p className="text-[10px] text-slate-500">
                                                            Venta: {isCancelled ? 'Pendiente' : `-${formatMoney(order.meli_fee)}`}
                                                        </p>
                                                    )}
                                                    <p className="text-[10px] text-slate-500">
                                                        Envío ida: {order.shipping_outbound !== null
                                                            ? `-${formatMoney(order.shipping_outbound)}`
                                                            : (order.shipping_fee !== null ? `-${formatMoney(order.shipping_fee)}` : 'Desconocido')}
                                                        {order.shipping_bonus > 0 && ` / Bonif +${formatMoney(order.shipping_bonus)}`}
                                                        {order.shipping_is_prorated && (
                                                            <span> (1/{order.shipping_shared_orders_count})</span>
                                                        )}
                                                    </p>
                                                    {(order.shipping_return_informed !== null || order.shipping_return_reconciled !== null) && (
                                                        <p className="text-[10px] text-amber-700 dark:text-amber-400">
                                                            Dev. inf: {order.shipping_return_informed !== null ? formatMoney(order.shipping_return_informed) : '—'}
                                                            {' · '}Conc: {order.shipping_return_reconciled !== null ? formatMoney(order.shipping_return_reconciled) : 'No conc.'}
                                                        </p>
                                                    )}
                                                    <div>
                                                        {renderFeeSourceBadge(order)}
                                                    </div>
                                                    <div>{renderShippingBadge(order)}</div>
                                                </div>
                                            </td>

                                            <td className="py-3 px-3 text-right text-slate-600 dark:text-neutral-400">
                                                <div className="space-y-0.5">
                                                    <p className="font-medium text-purple-700 dark:text-purple-400">
                                                        {order.taxes_fee !== null ? `-${formatMoney(order.taxes_fee)}` : (isCancelled ? 'Pendiente' : 'Desconocido')}
                                                    </p>
                                                    {(order.tax_iva_original !== null || order.tax_isr_original !== null) ? (
                                                        <div className="text-[10px] text-slate-400 space-y-0.5">
                                                            <p>IVA: {formatMoney(order.tax_iva_original ?? 0)} / Reemb: {formatMoney(order.tax_iva_refunded ?? 0)}</p>
                                                            <p>ISR: {formatMoney(order.tax_isr_original ?? 0)} / Reemb: {formatMoney(order.tax_isr_refunded ?? 0)}</p>
                                                        </div>
                                                    ) : (order.taxes_fee !== null && !isCancelled && (
                                                        <p className="text-[10px] text-slate-400">
                                                            IVA {formatMoney(order.iva_fee)} · ISR {formatMoney(order.isr_fee)}
                                                        </p>
                                                    ))}
                                                    <div>{renderTaxBadge(order)}</div>
                                                </div>
                                            </td>

                                            <td className="py-3 px-3 text-right font-medium text-slate-700 dark:text-neutral-300">
                                                {isCancelled && order.cost_status !== 'cancelled_with_original_cost' ? 'Pendiente' : (
                                                    <div className="space-y-0.5">
                                                        <p>{order.product_cost !== null ? `-${formatMoney(order.product_cost)}` : 'No identificado'}</p>
                                                        <div>{renderCostBadge(order)}</div>
                                                    </div>
                                                )}
                                            </td>

                                            <td className="py-3 px-3 text-right font-bold">
                                                {isCancelled ? (
                                                    <StatusPill label="Pendiente" tone="amber" />
                                                ) : order.operating_profit_estimated === null ? (
                                                    <StatusPill label="Incompleto" tone="slate" />
                                                ) : (
                                                    <span className={order.operating_profit_estimated >= 0 ? 'text-sky-700 dark:text-sky-400' : 'text-rose-600 dark:text-rose-400'}>
                                                        {order.operating_profit_estimated >= 0 ? '+' : ''}{formatMoney(order.operating_profit_estimated)}
                                                    </span>
                                                )}
                                            </td>

                                            <td className="py-3 px-3 text-right font-black">
                                                {isCancelled ? (
                                                    <StatusPill label="Pendiente conciliar" tone="rose" />
                                                ) : order.net_profit === null ? (
                                                    <StatusPill label="Incompleto" tone="amber" />
                                                ) : order.net_profit >= 0 ? (
                                                    <span className="text-emerald-600 dark:text-emerald-400">
                                                        +{formatMoney(order.net_profit)}
                                                    </span>
                                                ) : (
                                                    <span className="text-rose-600 dark:text-rose-400">
                                                        {formatMoney(order.net_profit)}
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    )
                                })}
                            </tbody>
                        </table>
                    </div>

                    <div className="mt-5 flex items-center justify-between border-t border-slate-100 pt-4 dark:border-neutral-800 print:hidden">
                        <Pagination links={orders.links} only={['orders', 'filters']} />
                    </div>
                </div>

                {/* CONCILIACIÓN ECONÓMICA CONSOLIDADA (PASO 3.3 — SYSCOM VS LLANTAS) */}
                {metrics.consolidated?.all && (
                    <div className="rounded-2xl border border-indigo-200/80 bg-white p-6 shadow-xs dark:border-indigo-900/50 dark:bg-neutral-900">
                        <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 pb-4 dark:border-neutral-800">
                            <div>
                                <h2 className="text-lg font-black text-slate-900 dark:text-white">
                                    Conciliación Económica Consolidada (Syscom &amp; Llantas)
                                </h2>
                                <p className="text-xs text-slate-500 dark:text-neutral-400">
                                    Cobertura conciliada: <strong>{metrics.consolidated.all.reconciled_orders_count} / {metrics.consolidated.all.total_orders_count}</strong> órdenes ({metrics.consolidated.all.coverage_pct}%).
                                    Las órdenes incompletas se mantienen visibles con sus motivos pendientes.
                                </p>
                            </div>
                            <span className={`inline-flex items-center rounded-full px-3 py-1 text-xs font-bold ${
                                metrics.consolidated.all.has_incomplete_orders
                                    ? 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                                    : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                            }`}>
                                {metrics.consolidated.all.pending_orders_count} pendientes de conciliación
                            </span>
                        </div>

                        <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Ventas Originales</p>
                                <p className="mt-1 text-lg font-black text-slate-900 dark:text-white">{formatMoney(metrics.consolidated.all.original_sales)}</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Reembolsos Confirmados</p>
                                <p className="mt-1 text-lg font-black text-rose-600 dark:text-rose-400">
                                    {metrics.consolidated.all.confirmed_refunds !== null ? formatMoney(metrics.consolidated.all.confirmed_refunds) : 'Sin confirmar'}
                                </p>
                                <p className="text-[10px] text-slate-400">Cob: {metrics.consolidated.all.confirmed_refunds_coverage}/{metrics.consolidated.all.total_orders_count}</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Utilidad Conciliada</p>
                                <p className="mt-1 text-lg font-black text-emerald-600 dark:text-emerald-400">
                                    {metrics.consolidated.all.reconciled_profit !== null ? formatMoney(metrics.consolidated.all.reconciled_profit) : 'Pendiente'}
                                </p>
                                <p className="text-[10px] text-slate-400">Cob: {metrics.consolidated.all.reconciled_profit_coverage}/{metrics.consolidated.all.total_orders_count}</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Pérdidas Definitivas</p>
                                <p className="mt-1 text-lg font-black text-rose-600 dark:text-rose-400">{formatMoney(metrics.consolidated.all.definitive_losses)}</p>
                                <p className="text-[10px] text-slate-400">{metrics.consolidated.all.definitive_losses_count} órdenes</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Capital Comprometido</p>
                                <p className="mt-1 text-lg font-black text-amber-600 dark:text-amber-400">
                                    {metrics.consolidated.all.committed_capital !== null ? formatMoney(metrics.consolidated.all.committed_capital) : 'Desconocido'}
                                </p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Activo Recuperable</p>
                                <p className="mt-1 text-lg font-black text-emerald-700 dark:text-emerald-400">
                                    {metrics.consolidated.all.recoverable_merchandise_value !== null ? formatMoney(metrics.consolidated.all.recoverable_merchandise_value) : 'Pendiente'}
                                </p>
                                <p className="text-[10px] text-slate-400">Mercancía (no efectivo)</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Recup. Prov. Pendientes</p>
                                <p className="mt-1 text-lg font-black text-amber-600 dark:text-amber-400">
                                    {metrics.consolidated.all.provider_recoveries_pending !== null ? formatMoney(metrics.consolidated.all.provider_recoveries_pending) : 'Desconocido'}
                                </p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Recup. Prov. Aplicadas</p>
                                <p className="mt-1 text-lg font-black text-sky-600 dark:text-sky-400">{formatMoney(metrics.consolidated.all.provider_recoveries_applied)}</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Flujo Efectivo Conciliado</p>
                                <p className="mt-1 text-lg font-black text-indigo-600 dark:text-indigo-400">
                                    {metrics.consolidated.all.reconciled_cashflow !== null ? formatMoney(metrics.consolidated.all.reconciled_cashflow) : 'Pendiente'}
                                </p>
                                <p className="text-[10px] text-slate-400">Cob: {metrics.consolidated.all.reconciled_cashflow_coverage}/{metrics.consolidated.all.total_orders_count}</p>
                            </div>
                            <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                                <p className="text-[10px] font-bold uppercase text-slate-500">Syscom vs Llantas (Conc.)</p>
                                <p className="mt-1 text-xs font-bold text-amber-700 dark:text-amber-400">
                                    SYSCOM: {metrics.consolidated.syscom?.reconciled_orders_count ?? 0}/{metrics.consolidated.syscom?.total_orders_count ?? 0}
                                </p>
                                <p className="text-xs font-bold text-blue-700 dark:text-blue-400">
                                    Llantas: {metrics.consolidated.llantas?.reconciled_orders_count ?? 0}/{metrics.consolidated.llantas?.total_orders_count ?? 0}
                                </p>
                            </div>
                        </div>
                    </div>
                )}

                {/* SECCIÓN DEVOLUCIONES (SYSCOM & LLANTAS) */}
                <div id="devoluciones" className="rounded-2xl border border-slate-200 bg-white p-6 shadow-xs dark:border-neutral-800 dark:bg-neutral-900">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 pb-4 dark:border-neutral-800">
                        <div>
                            <h2 className="text-lg font-black text-slate-900 dark:text-white">Devoluciones (Syscom &amp; Llantas)</h2>
                            <p className="text-xs text-slate-500 dark:text-neutral-400">
                                Expedientes internos vinculados al ledger financiero de Mercado Libre. Sin modificación automática de existencias ni publicaciones.
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <select
                                value={returnStatus}
                                onChange={(e) => {
                                    const val = e.target.value
                                    setReturnStatus(val)
                                    router.get('/rentabilidad-comisiones', {
                                        period, from, to, channel, status, account_id: accountId, search,
                                        return_status: val, return_search: returnSearch, tab: 'devoluciones',
                                    }, { preserveState: true, preserveScroll: true, only: ['returnsSection', 'filters'] })
                                }}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs dark:border-neutral-700 dark:bg-neutral-800"
                            >
                                <option value="all">Todos los estados</option>
                                {Object.entries(returnsSection.status_labels || {}).map(([k, lbl]) => (
                                    <option key={k} value={k}>{lbl}</option>
                                ))}
                            </select>
                            <input
                                type="text"
                                placeholder="Buscar orden, SKU o reclamo..."
                                value={returnSearch}
                                onChange={(e) => setReturnSearch(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        router.get('/rentabilidad-comisiones', {
                                            period, from, to, channel, status, account_id: accountId, search,
                                            return_status: returnStatus, return_search: returnSearch, tab: 'devoluciones',
                                        }, { preserveState: true, preserveScroll: true, only: ['returnsSection', 'filters'] })
                                    }
                                }}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs dark:border-neutral-700 dark:bg-neutral-800"
                            />
                        </div>
                    </div>

                    {/* KPIs de Devoluciones */}
                    <div className="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-5">
                        <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                            <p className="text-[10px] font-bold uppercase text-slate-500">Devoluciones Pendientes</p>
                            <p className="mt-1 text-xl font-black text-amber-600 dark:text-amber-400">{returnsSection.kpis?.pending_count ?? 0}</p>
                        </div>
                        <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                            <p className="text-[10px] font-bold uppercase text-slate-500">Pérdidas Definitivas</p>
                            <p className="mt-1 text-xl font-black text-rose-600 dark:text-rose-400">{formatMoney(returnsSection.kpis?.definitive_loss_total ?? 0)}</p>
                        </div>
                        <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                            <p className="text-[10px] font-bold uppercase text-slate-500">Capital Recuperable</p>
                            <p className="mt-1 text-xl font-black text-emerald-600 dark:text-emerald-400">{formatMoney(returnsSection.kpis?.recoverable_capital_total ?? 0)}</p>
                        </div>
                        <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                            <p className="text-[10px] font-bold uppercase text-slate-500">Reembolsos Pend. Proveedor</p>
                            <p className="mt-1 text-xl font-black text-sky-600 dark:text-sky-400">{formatMoney(returnsSection.kpis?.pending_provider_refunds_total ?? 0)}</p>
                        </div>
                        <div className="rounded-xl border border-slate-200 p-3 dark:border-neutral-800">
                            <p className="text-[10px] font-bold uppercase text-slate-500">Costo Logístico Dev.</p>
                            <p className="mt-1 text-xl font-black text-slate-800 dark:text-neutral-200">{formatMoney(returnsSection.kpis?.return_logistic_cost_total ?? 0)}</p>
                        </div>
                    </div>

                    {/* Listado de Expedientes */}
                    <div className="mt-4 overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead>
                                <tr className="border-b border-slate-200 text-[11px] font-bold uppercase text-slate-500 dark:border-neutral-800">
                                    <th className="py-2.5 px-2">Expediente / Orden</th>
                                    <th className="py-2.5 px-2">Canal / SKU</th>
                                    <th className="py-2.5 px-2">Estados</th>
                                    <th className="py-2.5 px-2 text-right">Físico Rec./Afec.</th>
                                    <th className="py-2.5 px-2 text-right">Recup. Prov.</th>
                                    <th className="py-2.5 px-2 text-right">Val. Recup. Merc.</th>
                                    <th className="py-2.5 px-2 text-right">Pérdida Def.</th>
                                    <th className="py-2.5 px-2 text-right">Acción</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-neutral-800">
                                {(!returnsSection.cases || returnsSection.cases.length === 0) && (
                                    <tr>
                                        <td colSpan={8} className="py-8 text-center text-slate-500">
                                            Sin expedientes de devolución registrados para los filtros actuales.
                                        </td>
                                    </tr>
                                )}
                                {(returnsSection.cases || []).map((rc) => (
                                    <tr key={rc.id} className="hover:bg-slate-50/80 dark:hover:bg-neutral-800/40">
                                        <td className="py-2.5 px-2">
                                            <p className="font-bold text-slate-900 dark:text-white">Exp. #{rc.id} · Ord. #{rc.order_id}</p>
                                            <p className="text-[10px] text-slate-500">{rc.account_nickname}{rc.claim_id ? ` · Claim #${rc.claim_id}` : ''}</p>
                                        </td>
                                        <td className="py-2.5 px-2">
                                            <StatusPill label={rc.channel_label} tone={rc.channel === 'syscom' ? 'amber' : 'sky'} />
                                            <p className="mt-0.5 font-mono text-[10px] text-slate-500">{rc.sku}</p>
                                        </td>
                                        <td className="py-2.5 px-2 space-y-0.5">
                                            <div><StatusPill label={rc.status_label} tone={rc.status === 'conciliado' ? 'emerald' : 'amber'} /></div>
                                            <p className="text-[10px] text-slate-500">ML: {rc.ml_financial_status}</p>
                                        </td>
                                        <td className="py-2.5 px-2 text-right font-mono">
                                            {rc.total_physical_received} / {rc.total_physical_affected}
                                        </td>
                                        <td className="py-2.5 px-2 text-right font-semibold text-sky-700 dark:text-sky-400">
                                            {formatMoney(rc.economics?.received_provider_recoveries ?? 0)}
                                        </td>
                                        <td className="py-2.5 px-2 text-right font-semibold text-emerald-700 dark:text-emerald-400">
                                            {rc.economics?.recoverable_merchandise_value !== null
                                                ? formatMoney(rc.economics.recoverable_merchandise_value)
                                                : 'Pendiente'}
                                        </td>
                                        <td className="py-2.5 px-2 text-right font-black text-rose-600 dark:text-rose-400">
                                            {rc.economics?.definitive_loss !== null
                                                ? formatMoney(rc.economics.definitive_loss)
                                                : 'Pendiente'}
                                        </td>
                                        <td className="py-2.5 px-2 text-right">
                                            <Link
                                                href={`/rentabilidad-comisiones/devoluciones/${rc.id}`}
                                                className="inline-flex items-center rounded-lg bg-slate-900 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-slate-800 dark:bg-indigo-600"
                                            >
                                                Ver detalle
                                            </Link>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>

                {/* CONCILIACIÓN MERCADO PAGO (IMPORTACIÓN DE REPORTES OFICIALES CSV) */}
                <div id="mercado-pago" className="rounded-2xl border border-sky-200/80 bg-white p-6 shadow-xs dark:border-sky-900/50 dark:bg-neutral-900">
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 pb-4 dark:border-neutral-800">
                        <div>
                            <h2 className="text-lg font-black text-slate-900 dark:text-white">Conciliación Mercado Pago (Reportes Oficiales CSV)</h2>
                            <p className="text-xs text-slate-500 dark:text-neutral-400">
                                Soporta Reporte de Liberaciones y Todas las Transacciones (México, MXN). Previsualización sin escrituras financieras y confirmación explícita anti-doble-conteo.
                            </p>
                        </div>
                    </div>

                    <form
                        onSubmit={(e) => {
                            e.preventDefault()
                            if (!mpAccountId || !mpFile) return
                            setMpUploading(true)
                            router.post('/rentabilidad-comisiones/mercado-pago/preview', {
                                meli_account_id: mpAccountId,
                                report_file: mpFile,
                            }, {
                                forceFormData: true,
                                preserveScroll: true,
                                onFinish: () => setMpUploading(false),
                            })
                        }}
                        className="mt-4 flex flex-wrap items-end gap-3 text-xs"
                    >
                        <div>
                            <label className="block font-semibold text-slate-600 dark:text-neutral-300">Cuenta Mercado Libre</label>
                            <select
                                value={mpAccountId}
                                onChange={(e) => setMpAccountId(e.target.value)}
                                className="mt-1 rounded-lg border border-slate-300 px-3 py-2 dark:border-neutral-700 dark:bg-neutral-800"
                            >
                                {(accounts || []).map((acc) => (
                                    <option key={acc.id} value={acc.id}>{acc.nickname}</option>
                                ))}
                            </select>
                        </div>
                        <div className="flex-1 min-w-[220px]">
                            <label className="block font-semibold text-slate-600 dark:text-neutral-300">Archivo CSV oficial (.csv)</label>
                            <input
                                type="file"
                                accept=".csv,.txt"
                                onChange={(e) => setMpFile(e.target.files?.[0] || null)}
                                className="mt-1 block w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                            />
                        </div>
                        <button
                            type="submit"
                            disabled={mpUploading || !mpFile || !mpAccountId}
                            className="rounded-lg bg-sky-600 px-4 py-2 font-bold text-white hover:bg-sky-700 disabled:opacity-50"
                        >
                            {mpUploading ? 'Analizando...' : 'Previsualizar CSV'}
                        </button>
                    </form>

                    {mercadoPagoSection?.activeImport && (
                        <div className="mt-5 rounded-xl border border-slate-200 p-4 dark:border-neutral-800 space-y-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="text-xs">
                                    <p className="font-bold text-slate-900 dark:text-white">
                                        Importación #{mercadoPagoSection.activeImport.id} · {mercadoPagoSection.activeImport.original_filename}
                                    </p>
                                    <p className="text-slate-500">
                                        Tipo: <strong>{mercadoPagoSection.activeImport.report_type}</strong> · Periodo: <strong>{mercadoPagoSection.activeImport.period_from || '—'} a {mercadoPagoSection.activeImport.period_to || '—'}</strong> · Moneda: <strong>{mercadoPagoSection.activeImport.currency_id || '—'}</strong> · Estado: <strong>{mercadoPagoSection.activeImport.status}</strong>
                                    </p>
                                </div>
                                {mercadoPagoSection.activeImport.status === 'previewed' && (
                                    <button
                                        type="button"
                                        onClick={() => router.post(`/rentabilidad-comisiones/mercado-pago/${mercadoPagoSection.activeImport.id}/confirm`, {}, { preserveScroll: true })}
                                        className="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-700"
                                    >
                                        Confirmar importación
                                    </button>
                                )}
                            </div>

                            <div className="grid grid-cols-3 gap-2 sm:grid-cols-6 text-xs">
                                <div className="rounded-lg bg-slate-50 p-2 dark:bg-neutral-800"><p className="text-[10px] text-slate-500">Total</p><p className="font-black">{mercadoPagoSection.activeImport.total_rows}</p></div>
                                <div className="rounded-lg bg-emerald-50 p-2 dark:bg-emerald-950/30"><p className="text-[10px] text-emerald-700">Conciliadas</p><p className="font-black text-emerald-700">{mercadoPagoSection.activeImport.matched_rows}</p></div>
                                <div className="rounded-lg bg-slate-50 p-2 dark:bg-neutral-800"><p className="text-[10px] text-slate-500">Duplicadas</p><p className="font-black">{mercadoPagoSection.activeImport.duplicate_rows}</p></div>
                                <div className="rounded-lg bg-amber-50 p-2 dark:bg-amber-950/30"><p className="text-[10px] text-amber-700">Sin orden</p><p className="font-black text-amber-700">{mercadoPagoSection.activeImport.unmatched_rows}</p></div>
                                <div className="rounded-lg bg-purple-50 p-2 dark:bg-purple-950/30"><p className="text-[10px] text-purple-700">Ambiguas</p><p className="font-black text-purple-700">{mercadoPagoSection.activeImport.ambiguous_rows}</p></div>
                                <div className="rounded-lg bg-rose-50 p-2 dark:bg-rose-950/30"><p className="text-[10px] text-rose-700">Rechazadas</p><p className="font-black text-rose-700">{mercadoPagoSection.activeImport.rejected_rows}</p></div>
                            </div>

                            {mercadoPagoSection.activeImport.summary_meta?.fatal_error && (
                                <p className="rounded-lg bg-rose-50 p-2 text-xs font-semibold text-rose-700">
                                    {mercadoPagoSection.activeImport.summary_meta.fatal_error}
                                </p>
                            )}

                            <div className="overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 text-[10px] font-bold uppercase text-slate-500 dark:border-neutral-800">
                                            <th className="py-2 px-2">Fila</th>
                                            <th className="py-2 px-2">SOURCE_ID / Orden</th>
                                            <th className="py-2 px-2">Categoría</th>
                                            <th className="py-2 px-2">Alcance</th>
                                            <th className="py-2 px-2">Estado</th>
                                            <th className="py-2 px-2 text-right">Neto</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-neutral-800">
                                        {(mercadoPagoSection.activeImport.rows || []).map((r) => (
                                            <tr key={r.id}>
                                                <td className="py-1.5 px-2 font-mono">{r.row_number}</td>
                                                <td className="py-1.5 px-2 font-mono">{r.source_id || '—'} {r.order_id ? `→ #${r.order_id}` : ''}</td>
                                                <td className="py-1.5 px-2">{r.movement_category || '—'}</td>
                                                <td className="py-1.5 px-2">
                                                    <StatusPill
                                                        label={r.recognition_scope === 'economic_and_cash' ? 'Económico + Efectivo' : (r.recognition_scope === 'cash_only' ? 'Solo Efectivo' : 'No económico')}
                                                        tone={r.recognition_scope === 'economic_and_cash' ? 'purple' : (r.recognition_scope === 'cash_only' ? 'sky' : 'slate')}
                                                    />
                                                </td>
                                                <td className="py-1.5 px-2">
                                                    <StatusPill label={r.row_status} tone={r.row_status === 'matched' ? 'emerald' : (r.row_status === 'rejected' ? 'rose' : 'amber')} />
                                                    {r.validation_error && <p className="text-[10px] text-rose-600">{r.validation_error}</p>}
                                                </td>
                                                <td className="py-1.5 px-2 text-right font-bold">{formatMoney(r.net_amount)}</td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}

                    {/* Historial de importaciones */}
                    {(mercadoPagoSection?.history || []).length > 0 && (
                        <div className="mt-5">
                            <h3 className="text-xs font-bold uppercase text-slate-500">Historial de importaciones</h3>
                            <div className="mt-2 overflow-x-auto">
                                <table className="w-full text-left text-xs">
                                    <thead>
                                        <tr className="border-b border-slate-200 text-[10px] uppercase text-slate-500 dark:border-neutral-800">
                                            <th className="py-2 px-2">ID / Archivo</th>
                                            <th className="py-2 px-2">Cuenta / Tipo</th>
                                            <th className="py-2 px-2">Estado</th>
                                            <th className="py-2 px-2 text-right">Eventos / Vínculos</th>
                                            <th className="py-2 px-2 text-right">Acción</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-slate-100 dark:divide-neutral-800">
                                        {mercadoPagoSection.history.map((h) => (
                                            <tr key={h.id}>
                                                <td className="py-2 px-2 font-medium">#{h.id} · {h.original_filename} <span className="text-[10px] text-slate-400">({h.file_sha256})</span></td>
                                                <td className="py-2 px-2">{h.account_nickname} · {h.report_type}</td>
                                                <td className="py-2 px-2"><StatusPill label={h.status} tone={h.status === 'confirmed' ? 'emerald' : (h.status === 'failed' ? 'rose' : 'amber')} /></td>
                                                <td className="py-2 px-2 text-right font-mono">{h.events_created} ev / {h.links_created} lnk</td>
                                                <td className="py-2 px-2 text-right">
                                                    <Link href={`/rentabilidad-comisiones?tab=mercado_pago&mp_import_id=${h.id}`} className="text-sky-600 hover:underline font-semibold">
                                                        Ver
                                                    </Link>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    )}
                </div>

                {/* CIERRES MENSUALES Y COMISIONES AUDITABLES (PASO 4) */}
                <div id="cierres-comisiones" className="rounded-2xl border border-emerald-200/80 bg-white p-6 shadow-xs dark:border-emerald-900/50 dark:bg-neutral-900">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 pb-4 dark:border-neutral-800">
                        <div>
                            <h2 className="text-lg font-black text-slate-900 dark:text-white">Cierres Mensuales y Comisiones</h2>
                            <p className="text-xs text-slate-500 dark:text-neutral-400">
                                Liquidaciones oficiales basadas en reglas expresamente autorizadas y snapshots inmutables. Sin transferencias bancarias automáticas.
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2 text-xs">
                            <input
                                type="month"
                                value={closePeriod}
                                onChange={(e) => {
                                    const val = e.target.value
                                    setClosePeriod(val)
                                    router.get('/rentabilidad-comisiones', {
                                        period, from, to, channel, status, account_id: accountId, search,
                                        close_period: val, tab: 'cierres',
                                    }, { preserveState: true, preserveScroll: true, only: ['monthlyClosesSection', 'filters'] })
                                }}
                                className="rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                            />
                            <button
                                type="button"
                                onClick={() => router.post('/rentabilidad-comisiones/cierres/generar', {
                                    period_ym: closePeriod,
                                    channel: 'syscom',
                                    meli_account_id: accountId !== 'all' ? accountId : null,
                                }, { preserveScroll: true })}
                                className="rounded-lg bg-amber-600 px-3 py-1.5 font-bold text-white hover:bg-amber-700"
                            >
                                Generar borrador SYSCOM
                            </button>
                            <button
                                type="button"
                                onClick={() => router.post('/rentabilidad-comisiones/cierres/generar', {
                                    period_ym: closePeriod,
                                    channel: 'llantas',
                                    meli_account_id: accountId !== 'all' ? accountId : null,
                                }, { preserveScroll: true })}
                                className="rounded-lg bg-blue-600 px-3 py-1.5 font-bold text-white hover:bg-blue-700"
                            >
                                Generar borrador Llantas
                            </button>
                        </div>
                    </div>

                    {/* Simulador independiente por canal (NO modifica reglas contractuales ni crea cierres) */}
                    <div className="mt-4 rounded-xl border border-slate-200 bg-slate-50/70 p-4 dark:border-neutral-800 dark:bg-neutral-800/40">
                        <p className="text-xs font-bold uppercase text-slate-600 dark:text-neutral-300">
                            Simulador independiente por canal (solo referencial · no modifica reglas ni crea cierres)
                        </p>
                        <div className="mt-2 grid grid-cols-1 gap-4 sm:grid-cols-2 text-xs">
                            <div className="flex items-center justify-between gap-3 rounded-lg bg-white p-3 dark:bg-neutral-900">
                                <div>
                                    <p className="font-bold text-amber-700 dark:text-amber-400">SYSCOM</p>
                                    <p className="text-[11px] text-slate-500">
                                        Utilidad conciliada: {formatMoney(metrics.consolidated?.syscom?.reconciled_profit ?? 0)}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        step="0.5"
                                        value={simSyscomPct}
                                        onChange={(e) => setSimSyscomPct(Number(e.target.value))}
                                        className="w-16 rounded border border-slate-300 px-2 py-1 text-right dark:border-neutral-700 dark:bg-neutral-800"
                                    />
                                    <span>% →</span>
                                    <strong className="text-emerald-700 dark:text-emerald-400">
                                        {formatMoney(Math.max(0, Number(metrics.consolidated?.syscom?.reconciled_profit ?? 0)) * (simSyscomPct / 100))}
                                    </strong>
                                </div>
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-lg bg-white p-3 dark:bg-neutral-900">
                                <div>
                                    <p className="font-bold text-blue-700 dark:text-blue-400">Llantas</p>
                                    <p className="text-[11px] text-slate-500">
                                        Utilidad conciliada: {formatMoney(metrics.consolidated?.llantas?.reconciled_profit ?? 0)}
                                    </p>
                                </div>
                                <div className="flex items-center gap-2">
                                    <input
                                        type="number"
                                        min={0}
                                        max={100}
                                        step="0.5"
                                        value={simLlantasPct}
                                        onChange={(e) => setSimLlantasPct(Number(e.target.value))}
                                        className="w-16 rounded border border-slate-300 px-2 py-1 text-right dark:border-neutral-700 dark:bg-neutral-800"
                                    />
                                    <span>% →</span>
                                    <strong className="text-emerald-700 dark:text-emerald-400">
                                        {formatMoney(Math.max(0, Number(metrics.consolidated?.llantas?.reconciled_profit ?? 0)) * (simLlantasPct / 100))}
                                    </strong>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Listado de cierres del mes */}
                    <div className="mt-4 overflow-x-auto">
                        <table className="w-full text-left text-xs">
                            <thead>
                                <tr className="border-b border-slate-200 text-[10px] font-bold uppercase text-slate-500 dark:border-neutral-800">
                                    <th className="py-2 px-2">Periodo / Canal</th>
                                    <th className="py-2 px-2">Estado / Cobertura</th>
                                    <th className="py-2 px-2 text-right">Utilidad Conc.</th>
                                    <th className="py-2 px-2 text-right">Base Elegible</th>
                                    <th className="py-2 px-2 text-right">% / Com. Calc.</th>
                                    <th className="py-2 px-2 text-right">Ajustes Ant.</th>
                                    <th className="py-2 px-2 text-right">Autorizada / Pagada</th>
                                    <th className="py-2 px-2 text-right">Acciones</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100 dark:divide-neutral-800">
                                {(monthlyClosesSection?.closes || []).length === 0 && (
                                    <tr>
                                        <td colSpan={8} className="py-6 text-center text-slate-500">
                                            Sin cierres mensuales generados para {closePeriod}.
                                        </td>
                                    </tr>
                                )}
                                {(monthlyClosesSection?.closes || []).map((c) => (
                                    <tr key={c.id}>
                                        <td className="py-2 px-2">
                                            <p className="font-bold text-slate-900 dark:text-white">#{c.id} · {c.period_ym} · {c.channel.toUpperCase()}</p>
                                            <p className="text-[10px] text-slate-500">{c.account_nickname} · {c.beneficiary_name}</p>
                                        </td>
                                        <td className="py-2 px-2">
                                            <StatusPill label={c.status} tone={c.status === 'liquidado' || c.status === 'aprobado' ? 'emerald' : (c.status === 'anulado' ? 'rose' : 'amber')} />
                                            <p className="text-[10px] text-slate-500">{c.included_orders_count}/{c.total_orders_count} ({c.coverage_pct}%)</p>
                                        </td>
                                        <td className="py-2 px-2 text-right font-semibold">{formatMoney(c.reconciled_profit)}</td>
                                        <td className="py-2 px-2 text-right font-semibold">{formatMoney(c.eligible_base)}</td>
                                        <td className="py-2 px-2 text-right">{c.rate_pct}% · {formatMoney(c.calculated_commission)}</td>
                                        <td className="py-2 px-2 text-right">{formatMoney(c.prior_period_adjustments)}</td>
                                        <td className="py-2 px-2 text-right font-bold">
                                            {formatMoney(c.authorized_commission)} / <span className="text-emerald-600">{formatMoney(c.paid_commission)}</span>
                                        </td>
                                        <td className="py-2 px-2 text-right space-x-2">
                                            {c.status === 'listo_revision' && (
                                                <button
                                                    type="button"
                                                    onClick={() => router.post(`/rentabilidad-comisiones/cierres/${c.id}/aprobar`, {}, { preserveScroll: true })}
                                                    className="rounded bg-emerald-600 px-2 py-1 text-[10px] font-bold text-white"
                                                >
                                                    Aprobar
                                                </button>
                                            )}
                                            {c.status === 'aprobado' && !c.settlement_id && (
                                                <button
                                                    type="button"
                                                    onClick={() => router.post(`/rentabilidad-comisiones/cierres/${c.id}/liquidar`, {}, { preserveScroll: true })}
                                                    className="rounded bg-indigo-600 px-2 py-1 text-[10px] font-bold text-white"
                                                >
                                                    Autorizar Liq.
                                                </button>
                                            )}
                                            <a
                                                href={`/rentabilidad-comisiones/cierres/${c.id}/export-csv`}
                                                className="inline-block rounded bg-slate-800 px-2 py-1 text-[10px] font-bold text-white"
                                            >
                                                CSV
                                            </a>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </AppShell>
    )
}
