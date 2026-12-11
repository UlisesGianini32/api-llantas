import { useState } from 'react'
import { router } from '@inertiajs/react'
import { baseUrl, button, card, field, secondaryButton } from '@/Pages/Autopartes/Layout'

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
}

export default function MeliPublishPanel({
    branch,
    part,
    draft,
    selectedAccountId = null,
    flags = {},
    canApprove = false,
    canPreview = false,
    canPublish = false,
}) {
    const [channelPrice, setChannelPrice] = useState(draft?.channel_price_mxn || '')
    const [quantity, setQuantity] = useState(1)
    const [preview, setPreview] = useState(null)
    const [busy, setBusy] = useState(false)
    const [feedback, setFeedback] = useState(null)

    const previewEnabled = Boolean(flags.publish_preview_enabled) && canPreview && Boolean(selectedAccountId)
    const publishEnabled = Boolean(flags.publish_enabled) && canPublish && Boolean(selectedAccountId)

    const postJson = async (path, body) => {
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
        if (!res.ok) {
            const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null
            throw new Error(firstErr || data?.message || `Error HTTP ${res.status}`)
        }
        return data
    }

    const handleApproveChannelPrice = async (e) => {
        e.preventDefault()
        if (!canApprove || !selectedAccountId || !channelPrice) return
        setBusy(true)
        setFeedback(null)
        try {
            const res = await postJson(`/mercado-libre/${part.id}/precio-canal/aprobar`, {
                meli_account_id: selectedAccountId,
                channel_price_mxn: Number(channelPrice),
            })
            setFeedback({ type: 'success', text: `Precio de canal ML aprobado: $${res.channel_price_mxn} MXN.` })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const handlePreview = async () => {
        if (!previewEnabled) return
        setBusy(true)
        setFeedback(null)
        try {
            const res = await postJson(`/mercado-libre/${part.id}/vista-previa`, {
                meli_account_id: selectedAccountId,
                quantity: Number(quantity),
            })
            setPreview(res.preview)
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const handlePublish = async () => {
        if (!publishEnabled) return
        setBusy(true)
        setFeedback(null)
        try {
            const res = await postJson(`/mercado-libre/${part.id}/publicar`, {
                meli_account_id: selectedAccountId,
                quantity: Number(quantity),
            })
            setFeedback({
                type: res.publication?.local_status === 'published' ? 'success' : 'warning',
                text: `Estado publicación: ${res.publication?.local_status}${res.publication?.mlm_id ? ` · MLM: ${res.publication.mlm_id}` : ''}`,
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    return (
        <div className={`${card} space-y-4`}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">
                        Publicador Mercado Libre y cupo HMO (Fase 4)
                    </h2>
                    <p className="text-xs text-slate-500">
                        Precio específico de canal ML con aprobación explícita, vista previa sin escrituras y publicación controlada con máquina de estados anti-duplicados.
                    </p>
                </div>
            </div>

            {feedback && (
                <div className={`rounded-lg border px-3 py-2 text-xs ${
                    feedback.type === 'error'
                        ? 'border-red-200 bg-red-50 text-red-900'
                        : feedback.type === 'warning'
                            ? 'border-amber-200 bg-amber-50 text-amber-900'
                            : 'border-emerald-200 bg-emerald-50 text-emerald-900'
                }`}>
                    {feedback.text}
                </div>
            )}

            <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                <form onSubmit={handleApproveChannelPrice} className="flex items-end gap-2 md:col-span-2">
                    <div className="flex-1">
                        <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">
                            Precio canal Mercado Libre (MXN · independiente del precio POS)
                        </label>
                        <input
                            type="number"
                            step="0.01"
                            min="1"
                            disabled={!canApprove || !selectedAccountId}
                            value={channelPrice}
                            onChange={(e) => setChannelPrice(e.target.value)}
                            placeholder="Ej. 299.00"
                            className={`${field} w-full`}
                        />
                    </div>
                    <button type="submit" disabled={!canApprove || !selectedAccountId || busy || !channelPrice} className={secondaryButton}>
                        Aprobar precio ML
                    </button>
                </form>

                <div>
                    <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">
                        Cupo a asignar al canal (unidades físicas HMO)
                    </label>
                    <input
                        type="number"
                        min="1"
                        max="500"
                        value={quantity}
                        onChange={(e) => setQuantity(Math.max(1, Number(e.target.value) || 1))}
                        className={`${field} w-full`}
                    />
                </div>
            </div>

            <div className="flex flex-wrap gap-2">
                <button
                    type="button"
                    disabled={!previewEnabled || busy}
                    onClick={handlePreview}
                    title={previewEnabled ? 'Generar vista previa sin escrituras' : 'Requiere cuenta ML seleccionada, AUTOPARTES_MELI_PUBLISH_PREVIEW_ENABLED y permiso preview'}
                    className={secondaryButton}
                >
                    Vista previa (sin escrituras)
                </button>
                <button
                    type="button"
                    disabled={!publishEnabled || busy}
                    onClick={handlePublish}
                    title={publishEnabled ? 'Publicar en Mercado Libre' : 'Deshabilitado por bandera AUTOPARTES_MELI_PUBLISH_ENABLED / AUTOPARTES_MELI_WRITES_ENABLED'}
                    className={button}
                >
                    Publicar individualmente
                </button>
            </div>

            {preview && (
                <div className="space-y-3 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs dark:border-neutral-700 dark:bg-neutral-800/50">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-semibold">
                            Vista previa · SKU estable: <code>{preview.stable_sku}</code> · Cuenta: {preview.account?.nickname}
                        </span>
                        <span className={`rounded px-2 py-0.5 font-semibold ${preview.eligible ? 'bg-emerald-100 text-emerald-900' : 'bg-amber-100 text-amber-900'}`}>
                            {preview.eligible ? 'Elegible para publicar' : 'Bloqueada'}
                        </span>
                    </div>

                    {preview.blocking_reasons?.length > 0 && (
                        <ul className="list-disc pl-5 text-red-700 dark:text-red-300">
                            {preview.blocking_reasons.map((r, i) => <li key={i}>{r}</li>)}
                        </ul>
                    )}

                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <div className="rounded bg-white p-2 dark:bg-neutral-900">
                            <div className="text-[10px] text-slate-500">Físico HMO</div>
                            <div className="font-bold">{preview.stock?.physical_stock ?? 0}</div>
                        </div>
                        <div className="rounded bg-white p-2 dark:bg-neutral-900">
                            <div className="text-[10px] text-slate-500">Cupo ML actual</div>
                            <div className="font-bold">{preview.stock?.meli_allocated_quota ?? 0}</div>
                        </div>
                        <div className="rounded bg-white p-2 dark:bg-neutral-900">
                            <div className="text-[10px] text-slate-500">Comisión ML</div>
                            <div className="font-bold">
                                {preview.costs?.commission_mxn !== null && preview.costs?.commission_mxn !== undefined
                                    ? `$${preview.costs.commission_mxn} MXN`
                                    : 'Pendiente consulta oficial'}
                            </div>
                        </div>
                        <div className="rounded bg-white p-2 dark:bg-neutral-900">
                            <div className="text-[10px] text-slate-500">Envío ML</div>
                            <div className="font-bold">
                                {preview.costs?.shipping_mxn !== null && preview.costs?.shipping_mxn !== undefined
                                    ? `$${preview.costs.shipping_mxn} MXN`
                                    : 'Pendiente consulta oficial'}
                            </div>
                        </div>
                    </div>
                    <p className="text-[11px] italic text-slate-500">
                        {preview.costs?.note || 'Costos de comisión y envío pendientes de consulta oficial a Mercado Libre. Vista previa local; no sustituye validación oficial de ML.'}
                    </p>
                </div>
            )}
        </div>
    )
}
