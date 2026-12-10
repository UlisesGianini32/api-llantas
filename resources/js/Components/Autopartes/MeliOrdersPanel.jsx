import { useState } from 'react'
import { baseUrl, button, card, field, secondaryButton } from '@/Pages/Autopartes/Layout'

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
}

/**
 * 3.6: Interfaz operativa accesible para consultar pedidos HMO, confirmar despacho físico,
 * registrar devoluciones parciales idempotentes (return_receipt_key) y reintentar fallos de sincronización.
 */
export default function MeliOrdersPanel({ branch, flags = {} }) {
    const [open, setOpen] = useState(false)
    const [loading, setLoading] = useState(false)
    const [orders, setOrders] = useState([])
    const [failures, setFailures] = useState([])
    const [feedback, setFeedback] = useState(null)
    const [returnForm, setReturnForm] = useState({ orderId: null, quantity: 1, receiptKey: '', caseId: '' })

    const loadOrders = async () => {
        setLoading(true)
        setFeedback(null)
        try {
            const res = await fetch(`${baseUrl(branch)}/mercado-libre/pedidos`, {
                headers: { Accept: 'application/json' },
            })
            const data = await res.json().catch(() => ({}))
            if (!res.ok) throw new Error(data?.message || `HTTP ${res.status}`)
            setOrders(data.orders || [])
            setFailures(data.pending_failures || [])
            setOpen(true)
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setLoading(false)
        }
    }

    const postAction = async (path, body = {}) => {
        setLoading(true)
        setFeedback(null)
        try {
            const res = await fetch(`${baseUrl(branch)}${path}`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(body),
            })
            const data = await res.json().catch(() => ({}))
            if (!res.ok) throw new Error(data?.message || `HTTP ${res.status}`)
            setFeedback({ type: 'success', text: 'Operación registrada correctamente.' })
            await loadOrders()
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setLoading(false)
        }
    }

    const ordersActive = Boolean(flags.orders_processing_enabled)

    return (
        <div className={`${card} mt-4 space-y-3`}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">
                        Operación de pedidos HMO, despachos físicos y devoluciones
                    </h2>
                    <p className="text-xs text-slate-500">
                        {ordersActive
                            ? 'Confirmación física explícita de despacho, recepción idempotente de devoluciones y recuperación de fallos.'
                            : 'Deshabilitado durante el lanzamiento local (AUTOPARTES_MELI_ORDERS_PROCESSING_ENABLED=false).'}
                    </p>
                </div>
                <button
                    type="button"
                    disabled={!ordersActive || loading}
                    onClick={open ? () => setOpen(false) : loadOrders}
                    className={secondaryButton}
                >
                    {open ? 'Ocultar pedidos HMO' : 'Consultar pedidos HMO'}
                </button>
            </div>

            {feedback && (
                <div className={`rounded border px-3 py-2 text-xs ${feedback.type === 'error' ? 'border-red-200 bg-red-50 text-red-800' : 'border-emerald-200 bg-emerald-50 text-emerald-800'}`}>
                    {feedback.text}
                </div>
            )}

            {open && (
                <div className="space-y-4 text-xs">
                    {failures.length > 0 && (
                        <div className="rounded border border-amber-200 bg-amber-50 p-3 dark:border-amber-800 dark:bg-amber-950/40">
                            <div className="mb-2 font-semibold text-amber-900 dark:text-amber-200">
                                Fallos pendientes de recuperación ({failures.length})
                            </div>
                            <div className="space-y-2">
                                {failures.map((f) => (
                                    <div key={f.id} className="flex flex-wrap items-center justify-between gap-2 rounded bg-white p-2 dark:bg-neutral-900">
                                        <div>
                                            <span className="font-mono font-semibold">Orden {f.meli_order_id}</span>
                                            <span className="ml-2 text-slate-500">Intentos: {f.attempts}/{f.max_attempts}</span>
                                            {f.last_error && <div className="text-[11px] text-red-700">{f.last_error}</div>}
                                        </div>
                                        <button
                                            type="button"
                                            disabled={loading}
                                            onClick={() => postAction(`/mercado-libre/pedidos/recuperar/${f.id}`)}
                                            className={secondaryButton}
                                        >
                                            Reintentar recuperación
                                        </button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {orders.length === 0 ? (
                        <p className="text-slate-500">Sin pedidos HMO registrados en esta sucursal.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left">
                                <thead>
                                    <tr className="border-b text-[11px] text-slate-500">
                                        <th className="py-1.5 pr-2">Orden ML</th>
                                        <th className="py-1.5 pr-2">Partida</th>
                                        <th className="py-1.5 pr-2">Cant.</th>
                                        <th className="py-1.5 pr-2">Estado</th>
                                        <th className="py-1.5">Acciones físicas</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {orders.map((o) => (
                                        <tr key={o.id} className="border-b last:border-0">
                                            <td className="py-2 pr-2 font-mono">{o.meli_order_id}</td>
                                            <td className="py-2 pr-2 font-mono text-[11px]">{o.order_item_key}</td>
                                            <td className="py-2 pr-2">{o.quantity} (desp: {o.dispatched_quantity}, dev: {o.returned_quantity})</td>
                                            <td className="py-2 pr-2">{o.order_status}</td>
                                            <td className="flex flex-wrap gap-1.5 py-2">
                                                {!o.dispatched_at && o.order_status === 'reserved' && (
                                                    <button
                                                        type="button"
                                                        disabled={loading}
                                                        onClick={() => postAction(`/mercado-libre/pedidos/${o.id}/despachar`, {
                                                            physical_dispatch_confirmed: true,
                                                            quantity: o.quantity,
                                                        })}
                                                        className={button}
                                                    >
                                                        Confirmar despacho físico
                                                    </button>
                                                )}
                                                {o.dispatched_at && o.returned_quantity < o.dispatched_quantity && (
                                                    <button
                                                        type="button"
                                                        disabled={loading}
                                                        onClick={() => setReturnForm({
                                                            orderId: o.id,
                                                            quantity: 1,
                                                            receiptKey: `REC-${o.meli_order_id}-${Date.now()}`,
                                                            caseId: '',
                                                        })}
                                                        className={secondaryButton}
                                                    >
                                                        Registrar devolución física
                                                    </button>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}

                    {returnForm.orderId && (
                        <form
                            onSubmit={(e) => {
                                e.preventDefault()
                                postAction(`/mercado-libre/pedidos/${returnForm.orderId}/devolucion`, {
                                    physically_received: true,
                                    condition_ok: true,
                                    returned_quantity: Number(returnForm.quantity),
                                    return_receipt_key: returnForm.receiptKey.trim(),
                                    return_case_id: returnForm.caseId.trim() || null,
                                })
                                setReturnForm({ orderId: null, quantity: 1, receiptKey: '', caseId: '' })
                            }}
                            className="grid grid-cols-1 gap-2 rounded border border-slate-200 bg-slate-50 p-3 sm:grid-cols-4 dark:border-neutral-700 dark:bg-neutral-800"
                        >
                            <input
                                type="number"
                                min="1"
                                value={returnForm.quantity}
                                onChange={(e) => setReturnForm({ ...returnForm, quantity: e.target.value })}
                                placeholder="Cantidad recibida"
                                className={field}
                            />
                            <input
                                type="text"
                                required
                                value={returnForm.receiptKey}
                                onChange={(e) => setReturnForm({ ...returnForm, receiptKey: e.target.value })}
                                placeholder="Clave única recepción"
                                className={field}
                            />
                            <input
                                type="text"
                                value={returnForm.caseId}
                                onChange={(e) => setReturnForm({ ...returnForm, caseId: e.target.value })}
                                placeholder="Folio devolución (opcional)"
                                className={field}
                            />
                            <div className="flex gap-1.5">
                                <button type="submit" disabled={loading} className={button}>Confirmar</button>
                                <button type="button" onClick={() => setReturnForm({ orderId: null, quantity: 1, receiptKey: '', caseId: '' })} className={secondaryButton}>Cancelar</button>
                            </div>
                        </form>
                    )}
                </div>
            )}
        </div>
    )
}
