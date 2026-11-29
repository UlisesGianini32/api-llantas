import AppShell from '@/Components/layout/AppShell'
import { Head, Link, router, useForm } from '@inertiajs/react'
import { useState } from 'react'

function formatMoney(value) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return 'Desconocido'
    }
    return new Intl.NumberFormat('es-MX', {
        style: 'currency',
        currency: 'MXN',
        minimumFractionDigits: 2,
    }).format(Number(value))
}

function SourceTag({ type }) {
    const map = {
        auto: { label: 'Automático ML', cls: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950 dark:text-indigo-300' },
        manual: { label: 'Manual', cls: 'bg-sky-100 text-sky-800 dark:bg-sky-950 dark:text-sky-300' },
        estimated: { label: 'Estimado', cls: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' },
        unknown: { label: 'Desconocido', cls: 'bg-rose-100 text-rose-800 dark:bg-rose-950 dark:text-rose-300' },
    }
    const cfg = map[type] || map.unknown
    return (
        <span className={`inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-bold uppercase ${cfg.cls}`}>
            {cfg.label}
        </span>
    )
}

const CONDITION_LABELS = {
    nueva_vendible: 'Nueva y vendible',
    vendible_con_descuento: 'Vendible con descuento',
    danada: 'Dañada',
    no_recuperable: 'No recuperable',
    pendiente_inspeccion: 'Pendiente de inspección',
    no_recibida: 'No recibida',
}

const MOVEMENT_LABELS = {
    provider_refund: 'Reembolso proveedor',
    provider_credit_note: 'Nota de crédito proveedor',
    provider_penalty: 'Penalización / cargo administrativo',
    provider_shipping: 'Transporte al proveedor',
    internal_expense: 'Gasto interno documentado',
    manual_adjustment: 'Ajuste manual documentado',
    correction: 'Corrección auditable',
}

export default function ReturnShow({ returnCase, economics, conditions = [], movementTypes = [], restockFeatureEnabled = false, restockPreviews = {}, recoveredLots = [] }) {
    const ledger = economics?.ledger || {}

    const transitionForm = useForm({
        status: returnCase.allowed_transitions?.[0]?.value || returnCase.status,
        reason: '',
        version: returnCase.version,
    })

    const [receiptMap, setReceiptMap] = useState(() => {
        const init = {}
        ;(returnCase.items || []).forEach((it) => {
            init[it.id] = {
                qty_received_physical: it.qty_received_physical ?? 0,
                qty_shipped_back: it.qty_shipped_back ?? 0,
                mark_not_received: it.physical_condition === 'no_recibida',
            }
        })
        return init
    })
    const [receiptNotes, setReceiptNotes] = useState(returnCase.internal_notes || '')

    const syscomForm = useForm({
        syscom_rma_folio: returnCase.syscom_rma_folio || '',
        syscom_request_status: returnCase.syscom_request_status || 'not_requested',
        syscom_requested_at: returnCase.syscom_requested_at || '',
        syscom_shipped_at: returnCase.syscom_shipped_at || '',
        syscom_resolved_at: returnCase.syscom_resolved_at || '',
        syscom_credit_note_folio: returnCase.syscom_credit_note_folio || '',
        internal_notes: returnCase.internal_notes || '',
        reason: '',
    })

    const movementForm = useForm({
        return_case_item_id: '',
        movement_type: 'provider_refund',
        amount: '',
        currency_id: 'MXN',
        included_in_net_refund: false,
        reference_folio: '',
        reason: '',
    })

    const [inspectionDrafts, setInspectionDrafts] = useState(() => {
        const init = {}
        ;(returnCase.items || []).forEach((it) => {
            init[it.id] = {
                physical_condition: it.physical_condition || 'pendiente_inspeccion',
                recoverable_value: it.recoverable_value ?? '',
                qty_received_physical: it.qty_received_physical ?? 0,
                inspection_evidence: it.inspection_evidence || '',
                disposition: it.disposition || 'pendiente',
                reason: '',
            }
        })
        return init
    })

    const submitTransition = (e) => {
        e.preventDefault()
        transitionForm.post(`/rentabilidad-comisiones/devoluciones/${returnCase.id}/transition`, { preserveScroll: true })
    }

    const submitReceipt = (e) => {
        e.preventDefault()
        router.post(
            `/rentabilidad-comisiones/devoluciones/${returnCase.id}/receipt`,
            { items: receiptMap, internal_notes: receiptNotes },
            { preserveScroll: true },
        )
    }

    const submitSyscom = (e) => {
        e.preventDefault()
        syscomForm.post(`/rentabilidad-comisiones/devoluciones/${returnCase.id}/syscom`, { preserveScroll: true })
    }

    const submitInspection = (itemId) => {
        router.post(
            `/rentabilidad-comisiones/devoluciones/${returnCase.id}/items/${itemId}/inspection`,
            inspectionDrafts[itemId],
            { preserveScroll: true },
        )
    }

    const submitMovement = (e) => {
        e.preventDefault()
        movementForm.post(`/rentabilidad-comisiones/devoluciones/${returnCase.id}/movements`, {
            preserveScroll: true,
            onSuccess: () => movementForm.reset('amount', 'reference_folio', 'reason'),
        })
    }

    return (
        <AppShell>
            <Head title={`Expediente Devolución #${returnCase.id} — Orden ${returnCase.order_id}`} />

            <div className="space-y-6 pb-12">
                {/* ENCABEZADO */}
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <Link
                            href="/rentabilidad-comisiones?tab=devoluciones"
                            className="text-xs font-semibold text-indigo-600 hover:underline dark:text-indigo-400"
                        >
                            ← Volver a Rentabilidad y Devoluciones
                        </Link>
                        <div className="mt-1 flex flex-wrap items-center gap-2">
                            <h1 className="text-2xl font-black text-slate-900 dark:text-white">
                                Expediente de Devolución #{returnCase.id}
                            </h1>
                            <span className="rounded-md bg-slate-900 px-2.5 py-0.5 text-xs font-bold text-white dark:bg-neutral-700">
                                {returnCase.status_label}
                            </span>
                            <span className="rounded-md bg-amber-100 px-2 py-0.5 text-xs font-bold uppercase text-amber-800 dark:bg-amber-950 dark:text-amber-300">
                                {returnCase.channel}
                            </span>
                        </div>
                        <p className="mt-1 text-xs text-slate-500 dark:text-neutral-400">
                            Orden ML: <strong>#{returnCase.order_id}</strong> · Cuenta: <strong>{returnCase.account_nickname}</strong>
                            {returnCase.claim_id && <> · Reclamo: <strong>#{returnCase.claim_id}</strong></>}
                            {returnCase.return_id && <> · Return ID: <strong>#{returnCase.return_id}</strong></>}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-xs">
                        <SourceTag type="auto" />
                        <SourceTag type="manual" />
                        <SourceTag type="estimated" />
                        <SourceTag type="unknown" />
                    </div>
                </div>

                {/* RESUMEN ECONÓMICO */}
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between">
                            <p className="text-xs font-bold uppercase text-slate-500">Pérdida Definitiva</p>
                            <SourceTag type={economics.definitive_loss === null ? 'unknown' : 'auto'} />
                        </div>
                        <p className="mt-2 text-2xl font-black text-rose-600 dark:text-rose-400">
                            {economics.definitive_loss !== null ? formatMoney(economics.definitive_loss) : 'Pendiente'}
                        </p>
                        <p className="mt-1 text-[11px] text-slate-500">
                            Estado económico: <strong>{economics.economic_status}</strong>
                        </p>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between">
                            <p className="text-xs font-bold uppercase text-slate-500">Capital Comprometido</p>
                            <SourceTag type={economics.committed_capital === null ? 'unknown' : 'estimated'} />
                        </div>
                        <p className="mt-2 text-2xl font-black text-amber-600 dark:text-amber-400">
                            {economics.committed_capital !== null ? formatMoney(economics.committed_capital) : 'Desconocido'}
                        </p>
                        <p className="mt-1 text-[11px] text-slate-500">
                            Costo afectado: {economics.affected_acquisition_cost !== null ? formatMoney(economics.affected_acquisition_cost) : 'Desconocido'}
                        </p>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between">
                            <p className="text-xs font-bold uppercase text-slate-500">Valor Recuperable Mercancía</p>
                            <SourceTag type={economics.recoverable_merchandise_value === null ? 'unknown' : 'manual'} />
                        </div>
                        <p className="mt-2 text-2xl font-black text-emerald-600 dark:text-emerald-400">
                            {economics.recoverable_merchandise_value !== null ? formatMoney(economics.recoverable_merchandise_value) : 'Pendiente inspección'}
                        </p>
                        <p className="mt-1 text-[11px] text-slate-500">
                            Sin modificar existencias ni publicaciones ML en esta fase.
                        </p>
                    </div>

                    <div className="rounded-2xl border border-slate-200 bg-white p-4 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between">
                            <p className="text-xs font-bold uppercase text-slate-500">Recuperaciones Proveedor</p>
                            <SourceTag type="manual" />
                        </div>
                        <p className="mt-2 text-2xl font-black text-sky-600 dark:text-sky-400">
                            {formatMoney(economics.received_provider_recoveries)}
                        </p>
                        <p className="mt-1 text-[11px] text-slate-500">
                            Pendiente proveedor: {economics.pending_provider_refund !== null ? formatMoney(economics.pending_provider_refund) : 'Desconocido'}
                        </p>
                    </div>
                </div>

                {economics.missing_evidence?.length > 0 && (
                    <div className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/30 dark:text-amber-200">
                        <p className="font-bold">Evidencia pendiente para conciliación definitiva (no se asume pérdida $0):</p>
                        <ul className="mt-1 list-disc pl-5 space-y-0.5">
                            {economics.missing_evidence.map((m, idx) => (
                                <li key={idx}>{m}</li>
                            ))}
                        </ul>
                    </div>
                )}

                {/* INFORMACIÓN DE VENTA ORIGINAL + LEDGER AUTOMÁTICO ML */}
                <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between border-b border-slate-100 pb-3 dark:border-neutral-800">
                            <h2 className="text-sm font-bold text-slate-900 dark:text-white">Información Financiera Automática ML (Ledger)</h2>
                            <SourceTag type="auto" />
                        </div>
                        <dl className="mt-3 grid grid-cols-2 gap-3 text-xs">
                            <div>
                                <dt className="text-slate-500">Venta original</dt>
                                <dd className="font-bold text-slate-900 dark:text-white">{formatMoney(ledger.original_sale)}</dd>
                            </div>
                            <div>
                                <dt className="text-slate-500">Reembolso al comprador</dt>
                                <dd className="font-bold text-slate-900 dark:text-white">{ledger.buyer_refund !== null ? formatMoney(ledger.buyer_refund) : 'Sin evidencia suficiente'}</dd>
                            </div>
                            <div>
                                <dt className="text-slate-500">Comisión original / bonificada</dt>
                                <dd className="font-medium text-slate-800 dark:text-neutral-200">
                                    {formatMoney(ledger.commission_original)} / {formatMoney(ledger.commission_bonus)} (Neta: {formatMoney(ledger.commission_net)})
                                </dd>
                            </div>
                            <div>
                                <dt className="text-slate-500">Envío ida / bonificado</dt>
                                <dd className="font-medium text-slate-800 dark:text-neutral-200">
                                    {formatMoney(ledger.shipping_outbound)} / {formatMoney(ledger.shipping_bonus)}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-slate-500">Costo retorno informado / conciliado</dt>
                                <dd className="font-medium text-slate-800 dark:text-neutral-200">
                                    {formatMoney(ledger.shipping_return_informed)} / {ledger.shipping_return_reconciled !== null ? formatMoney(ledger.shipping_return_reconciled) : 'No conciliado'}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-slate-500">Retenciones IVA / ISR (solo flujo)</dt>
                                <dd className="font-medium text-slate-800 dark:text-neutral-200">
                                    IVA {formatMoney(ledger.tax_iva_original)} (Reemb. {formatMoney(ledger.tax_iva_refunded)}) · ISR {formatMoney(ledger.tax_isr_original)} (Reemb. {formatMoney(ledger.tax_isr_refunded)})
                                </dd>
                            </div>
                        </dl>
                    </div>

                    {/* CONTROL DE ESTADO */}
                    <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between border-b border-slate-100 pb-3 dark:border-neutral-800">
                            <h2 className="text-sm font-bold text-slate-900 dark:text-white">Estados Separados y Transición</h2>
                            <SourceTag type="manual" />
                        </div>
                        <div className="mt-3 grid grid-cols-3 gap-2 text-xs">
                            <div className="rounded-lg bg-slate-50 p-2 dark:bg-neutral-800">
                                <p className="text-[10px] text-slate-500">Financiero ML</p>
                                <p className="font-bold">{returnCase.ml_financial_status}</p>
                            </div>
                            <div className="rounded-lg bg-slate-50 p-2 dark:bg-neutral-800">
                                <p className="text-[10px] text-slate-500">Logístico</p>
                                <p className="font-bold">{returnCase.logistic_status}</p>
                            </div>
                            <div className="rounded-lg bg-slate-50 p-2 dark:bg-neutral-800">
                                <p className="text-[10px] text-slate-500">Inspección</p>
                                <p className="font-bold">{returnCase.inspection_status}</p>
                            </div>
                        </div>

                        <form onSubmit={submitTransition} className="mt-4 space-y-3">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <select
                                    value={transitionForm.data.status}
                                    onChange={(e) => transitionForm.setData('status', e.target.value)}
                                    className="rounded-lg border border-slate-300 px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-800"
                                >
                                    {(returnCase.allowed_transitions || []).map((opt) => (
                                        <option key={opt.value} value={opt.value}>{opt.label}</option>
                                    ))}
                                </select>
                                <input
                                    type="text"
                                    placeholder="Motivo del cambio de estado"
                                    value={transitionForm.data.reason}
                                    onChange={(e) => transitionForm.setData('reason', e.target.value)}
                                    className="rounded-lg border border-slate-300 px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-800"
                                />
                            </div>
                            <button
                                type="submit"
                                disabled={transitionForm.processing}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-xs font-bold text-white hover:bg-slate-800 dark:bg-indigo-600"
                            >
                                Actualizar estado
                            </button>
                        </form>
                    </div>
                </div>

                {/* RECEPCIÓN FÍSICA E INSPECCIÓN DE PARTIDAS */}
                <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                    <div className="flex items-center justify-between border-b border-slate-100 pb-3 dark:border-neutral-800">
                        <h2 className="text-sm font-bold text-slate-900 dark:text-white">Partidas, Recepción Física e Inspección</h2>
                        <SourceTag type="manual" />
                    </div>

                    <form onSubmit={submitReceipt} className="mt-4 space-y-4">
                        {(returnCase.items || []).map((item) => {
                            const draft = inspectionDrafts[item.id] || {}
                            return (
                                <div key={item.id} className="rounded-xl border border-slate-200 p-4 dark:border-neutral-800 space-y-3">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <p className="text-sm font-bold text-slate-900 dark:text-white">{item.title}</p>
                                            <p className="text-xs text-slate-500 font-mono">
                                                SKU: {item.sku || '—'} · Tipo: {item.compound_type} ({item.units_per_commercial_qty} pzas/u) · Vendidas: {item.commercial_qty_sold} com / {item.physical_qty_sold} fís
                                            </p>
                                        </div>
                                        <div className="text-right text-xs">
                                            <p>Costo unitario: <strong>{item.unit_acquisition_cost !== null ? formatMoney(item.unit_acquisition_cost) : 'Desconocido'}</strong></p>
                                            <p className="text-[10px] text-slate-500">Fuente: {item.cost_source}</p>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-4 text-xs">
                                        <div>
                                            <label className="block font-semibold text-slate-600">Recibidas físicamente</label>
                                            <input
                                                type="number"
                                                min={0}
                                                max={item.physical_qty_sold}
                                                value={receiptMap[item.id]?.qty_received_physical ?? 0}
                                                onChange={(e) => {
                                                    const val = Number(e.target.value)
                                                    setReceiptMap((prev) => ({ ...prev, [item.id]: { ...prev[item.id], qty_received_physical: val } }))
                                                    setInspectionDrafts((prev) => ({ ...prev, [item.id]: { ...prev[item.id], qty_received_physical: val } }))
                                                }}
                                                className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                            />
                                        </div>
                                        <div>
                                            <label className="block font-semibold text-slate-600">Clasificación física</label>
                                            <select
                                                value={draft.physical_condition}
                                                onChange={(e) => setInspectionDrafts((prev) => ({ ...prev, [item.id]: { ...prev[item.id], physical_condition: e.target.value } }))}
                                                className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                            >
                                                {conditions.map((c) => (
                                                    <option key={c} value={c}>{CONDITION_LABELS[c] || c}</option>
                                                ))}
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block font-semibold text-slate-600">Valor recuperable (MXN)</label>
                                            <input
                                                type="number"
                                                step="0.01"
                                                min={0}
                                                value={draft.recoverable_value}
                                                onChange={(e) => setInspectionDrafts((prev) => ({ ...prev, [item.id]: { ...prev[item.id], recoverable_value: e.target.value } }))}
                                                className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                            />
                                        </div>
                                        <div>
                                            <label className="block font-semibold text-slate-600">Destino / Evidencia</label>
                                            <input
                                                type="text"
                                                placeholder="Evidencia o destino"
                                                value={draft.inspection_evidence}
                                                onChange={(e) => setInspectionDrafts((prev) => ({ ...prev, [item.id]: { ...prev[item.id], inspection_evidence: e.target.value } }))}
                                                className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                            />
                                        </div>
                                    </div>

                                    <div className="flex justify-end">
                                        <button
                                            type="button"
                                            onClick={() => submitInspection(item.id)}
                                            className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-indigo-700"
                                        >
                                            Guardar inspección de partida
                                        </button>
                                    </div>
                                </div>
                            )
                        })}

                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <input
                                type="text"
                                placeholder="Observaciones internas de recepción física..."
                                value={receiptNotes}
                                onChange={(e) => setReceiptNotes(e.target.value)}
                                className="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-800"
                            />
                            <button
                                type="submit"
                                className="rounded-lg bg-emerald-600 px-4 py-2 text-xs font-bold text-white hover:bg-emerald-700"
                            >
                                Registrar recepción física
                            </button>
                        </div>
                    </form>
                </div>

                {/* GESTIÓN PROVEEDOR SYSCOM + MOVIMIENTOS ECONÓMICOS */}
                <div className="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    {returnCase.channel === 'syscom' && (
                        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                            <div className="flex items-center justify-between border-b border-slate-100 pb-3 dark:border-neutral-800">
                                <h2 className="text-sm font-bold text-slate-900 dark:text-white">Gestión RMA Proveedor (Syscom)</h2>
                                <SourceTag type="manual" />
                            </div>
                            <form onSubmit={submitSyscom} className="mt-4 space-y-3 text-xs">
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <label className="block font-semibold text-slate-600">Folio RMA</label>
                                        <input
                                            type="text"
                                            value={syscomForm.data.syscom_rma_folio}
                                            onChange={(e) => syscomForm.setData('syscom_rma_folio', e.target.value)}
                                            className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-semibold text-slate-600">Resultado solicitud</label>
                                        <select
                                            value={syscomForm.data.syscom_request_status}
                                            onChange={(e) => syscomForm.setData('syscom_request_status', e.target.value)}
                                            className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                        >
                                            <option value="not_requested">Sin solicitar</option>
                                            <option value="requested">Solicitado</option>
                                            <option value="shipped_to_provider">Enviado a Syscom</option>
                                            <option value="pending_refund">Pendiente reembolso</option>
                                            <option value="approved_full">Aprobado 100% (Reembolso total)</option>
                                            <option value="approved_partial">Aprobado parcial</option>
                                            <option value="rejected_recoverable">Rechazado — Mercancía recuperable</option>
                                            <option value="rejected_non_recoverable">Rechazado — Pérdida definitiva</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block font-semibold text-slate-600">Nota de crédito</label>
                                        <input
                                            type="text"
                                            value={syscomForm.data.syscom_credit_note_folio}
                                            onChange={(e) => syscomForm.setData('syscom_credit_note_folio', e.target.value)}
                                            className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                        />
                                    </div>
                                    <div>
                                        <label className="block font-semibold text-slate-600">Fecha envío a proveedor</label>
                                        <input
                                            type="date"
                                            value={syscomForm.data.syscom_shipped_at}
                                            onChange={(e) => syscomForm.setData('syscom_shipped_at', e.target.value)}
                                            className="mt-1 w-full rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                        />
                                    </div>
                                </div>
                                <button
                                    type="submit"
                                    disabled={syscomForm.processing}
                                    className="rounded-lg bg-amber-600 px-4 py-2 text-xs font-bold text-white hover:bg-amber-700"
                                >
                                    Guardar RMA Syscom
                                </button>
                            </form>
                        </div>
                    )}

                    <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                        <div className="flex items-center justify-between border-b border-slate-100 pb-3 dark:border-neutral-800">
                            <h2 className="text-sm font-bold text-slate-900 dark:text-white">Movimientos Económicos Inmutables</h2>
                            <SourceTag type="manual" />
                        </div>

                        <form onSubmit={submitMovement} className="mt-3 space-y-3 text-xs">
                            <div className="grid grid-cols-2 gap-3">
                                <select
                                    value={movementForm.data.movement_type}
                                    onChange={(e) => movementForm.setData('movement_type', e.target.value)}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                >
                                    {movementTypes.map((t) => (
                                        <option key={t} value={t}>{MOVEMENT_LABELS[t] || t}</option>
                                    ))}
                                </select>
                                <input
                                    type="number"
                                    step="0.01"
                                    placeholder="Importe MXN"
                                    value={movementForm.data.amount}
                                    onChange={(e) => movementForm.setData('amount', e.target.value)}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                />
                                <input
                                    type="text"
                                    placeholder="Folio / Nota de crédito (opcional)"
                                    value={movementForm.data.reference_folio}
                                    onChange={(e) => movementForm.setData('reference_folio', e.target.value)}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                />
                                <input
                                    type="text"
                                    placeholder="Motivo auditable (requerido)"
                                    value={movementForm.data.reason}
                                    onChange={(e) => movementForm.setData('reason', e.target.value)}
                                    className="rounded-lg border border-slate-300 px-2.5 py-1.5 dark:border-neutral-700 dark:bg-neutral-800"
                                />
                            </div>
                            {movementForm.data.movement_type === 'provider_penalty' && (
                                <label className="flex items-center gap-2 text-xs text-slate-600">
                                    <input
                                        type="checkbox"
                                        checked={movementForm.data.included_in_net_refund}
                                        onChange={(e) => movementForm.setData('included_in_net_refund', e.target.checked)}
                                    />
                                    Penalización ya descontada dentro del importe neto reembolsado (evita doble descuento)
                                </label>
                            )}
                            <button
                                type="submit"
                                disabled={movementForm.processing}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-xs font-bold text-white hover:bg-slate-800 dark:bg-indigo-600"
                            >
                                Registrar movimiento
                            </button>
                        </form>

                        <div className="mt-4 divide-y divide-slate-100 dark:divide-neutral-800">
                            {(returnCase.movements || []).map((m) => (
                                <div key={m.id} className="flex items-center justify-between py-2 text-xs">
                                    <div>
                                        <p className="font-bold text-slate-800 dark:text-neutral-200">
                                            {MOVEMENT_LABELS[m.movement_type] || m.movement_type}
                                            {m.included_in_net_refund && <span className="ml-1 text-[10px] text-amber-600">(incluida en neto)</span>}
                                        </p>
                                        <p className="text-[11px] text-slate-500">
                                            {m.reason} {m.reference_folio ? `· Ref: ${m.reference_folio}` : ''} · {m.user_name} · {m.occurred_at}
                                        </p>
                                    </div>
                                    <span className={`font-black ${m.amount >= 0 ? 'text-emerald-600' : 'text-rose-600'}`}>
                                        {m.amount >= 0 ? '+' : ''}{formatMoney(m.amount)}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>

                {/* VALORACIÓN RECUPERADA Y REINGRESO CONTROLADO A INVENTARIO (PASO 3.5) */}
                <div className="rounded-2xl border border-emerald-200 bg-white p-5 shadow-2xs dark:border-emerald-900/50 dark:bg-neutral-900">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-3 dark:border-neutral-800">
                        <div>
                            <h2 className="text-sm font-bold text-slate-900 dark:text-white">
                                Valoración Recuperada y Reingreso Controlado a Inventario
                            </h2>
                            <p className="text-[11px] text-slate-500">
                                Diferencia mercancía recuperada económicamente vs reincorporada físicamente. No sobrescribe costo maestro ni sincroniza publicaciones ML.
                            </p>
                        </div>
                        <span className={`rounded-full px-2.5 py-0.5 text-[10px] font-bold uppercase ${
                            restockFeatureEnabled
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300'
                                : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300'
                        }`}>
                            {restockFeatureEnabled ? 'Reingreso habilitado' : 'Reingreso deshabilitado por configuración'}
                        </span>
                    </div>

                    <div className="mt-4 space-y-3">
                        {(returnCase.items || []).map((item) => {
                            const prev = restockPreviews?.[item.id] || {}
                            return (
                                <div key={item.id} className="rounded-xl border border-slate-200 p-3 text-xs dark:border-neutral-800 space-y-2">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <p className="font-bold text-slate-900 dark:text-white">
                                            SKU: {item.sku || '—'} · Destino: {prev.target_source || '—'} ({prev.target_sku || 'Sin resolver'})
                                        </p>
                                        <span className="font-mono text-[11px] text-slate-600 dark:text-neutral-300">
                                            Recibidas: {prev.qty_received_physical ?? 0} · Aptas: {prev.eligible_physical_qty ?? 0} · Reingresadas: {prev.already_restocked_qty ?? 0} · Pendientes: {prev.remaining_eligible_qty ?? 0}
                                        </span>
                                    </div>
                                    <div className="grid grid-cols-3 gap-2 text-[11px]">
                                        <div className="rounded bg-slate-50 p-2 dark:bg-neutral-800">
                                            <span className="text-slate-500">Costo original u.: </span>
                                            <strong>{prev.original_unit_cost_cents !== null && prev.original_unit_cost_cents !== undefined ? formatMoney(prev.original_unit_cost_cents / 100) : 'Desconocido'}</strong>
                                        </div>
                                        <div className="rounded bg-emerald-50 p-2 dark:bg-emerald-950/30">
                                            <span className="text-emerald-700">Valor en libros u.: </span>
                                            <strong className="text-emerald-700">{prev.carrying_value_unit_cents !== null && prev.carrying_value_unit_cents !== undefined ? formatMoney(prev.carrying_value_unit_cents / 100) : 'Pendiente'}</strong>
                                        </div>
                                        <div className="rounded bg-rose-50 p-2 dark:bg-rose-950/30">
                                            <span className="text-rose-700">Deterioro u.: </span>
                                            <strong className="text-rose-700">{prev.impairment_unit_cents !== null && prev.impairment_unit_cents !== undefined ? formatMoney(prev.impairment_unit_cents / 100) : '—'}</strong>
                                        </div>
                                    </div>
                                    {prev.blocking_reasons?.length > 0 && (
                                        <ul className="list-disc pl-5 text-[11px] text-amber-700 dark:text-amber-400">
                                            {prev.blocking_reasons.map((br, i) => <li key={i}>{br}</li>)}
                                        </ul>
                                    )}
                                    {prev.can_restock && restockFeatureEnabled && (
                                        <button
                                            type="button"
                                            onClick={() => router.post(`/rentabilidad-comisiones/devoluciones/${returnCase.id}/items/${item.id}/restock`, {
                                                quantity: prev.remaining_eligible_qty,
                                                disposition: prev.disposition,
                                                reason: 'Confirmación manual de reingreso desde expediente de devolución',
                                            }, { preserveScroll: true })}
                                            className="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white hover:bg-emerald-700"
                                        >
                                            Confirmar reingreso ({prev.remaining_eligible_qty} pzas)
                                        </button>
                                    )}
                                </div>
                            )
                        })}
                    </div>

                    {recoveredLots.length > 0 && (
                        <div className="mt-4 border-t border-slate-100 pt-3 dark:border-neutral-800">
                            <h3 className="text-xs font-bold uppercase text-slate-500">Lotes Recuperados (Trazabilidad de Valor en Libros)</h3>
                            <div className="mt-2 divide-y divide-slate-100 text-xs dark:divide-neutral-800">
                                {recoveredLots.map((lot) => (
                                    <div key={lot.id} className="flex flex-wrap items-center justify-between gap-2 py-2">
                                        <div>
                                            <p className="font-bold text-slate-800 dark:text-neutral-200">
                                                Lote #{lot.id} · {lot.sku} · {lot.disposition} ({lot.status})
                                            </p>
                                            <p className="text-[11px] text-slate-500">
                                                Reingresadas: {lot.quantity_restocked} · Disponibles: {lot.quantity_available} · Consumidas: {lot.quantity_consumed} · Valor libros: {formatMoney(lot.carrying_value_unit)} (Deterioro: {formatMoney(lot.impairment_unit)})
                                            </p>
                                        </div>
                                        {lot.status === 'restocked' && lot.quantity_consumed === 0 && (
                                            <button
                                                type="button"
                                                onClick={() => router.post(`/rentabilidad-comisiones/devoluciones/${returnCase.id}/lots/${lot.id}/reverse`, {
                                                    reason: 'Reversión auditada desde detalle de expediente',
                                                }, { preserveScroll: true })}
                                                className="rounded-lg bg-rose-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-rose-700"
                                            >
                                                Revertir lote
                                            </button>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>

                {/* HISTORIAL DE CAMBIOS (AUDITORÍA) */}
                <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-2xs dark:border-neutral-800 dark:bg-neutral-900">
                    <h2 className="border-b border-slate-100 pb-3 text-sm font-bold text-slate-900 dark:text-white dark:border-neutral-800">
                        Historial de Cambios y Auditoría
                    </h2>
                    <div className="mt-3 divide-y divide-slate-100 text-xs dark:divide-neutral-800">
                        {(returnCase.audits || []).map((a) => (
                            <div key={a.id} className="py-2 flex flex-col gap-0.5 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <span className="font-bold text-slate-800 dark:text-neutral-200">{a.action}</span>
                                    {a.reason && <span className="ml-2 text-slate-600 dark:text-neutral-400">— {a.reason}</span>}
                                </div>
                                <span className="text-[11px] text-slate-400">
                                    {a.user_name} · {a.created_at}
                                </span>
                            </div>
                        ))}
                    </div>
                </div>
            </div>
        </AppShell>
    )
}
