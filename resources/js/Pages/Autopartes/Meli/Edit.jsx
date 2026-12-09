import { useState } from 'react'
import { Head, Link, router, useForm, usePage } from '@inertiajs/react'
import Layout, { baseUrl, button, card, field, secondaryButton } from '../Layout'

function formatMxn(value) {
    if (value === null || value === undefined || value === '') return 'Sin precio autorizado'
    const num = Number(value)
    if (Number.isNaN(num)) return 'Sin precio autorizado'
    return num.toLocaleString('es-MX', { style: 'currency', currency: 'MXN' })
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
}

export default function Edit({
    branch,
    part,
    stock = { physical: 0, reserved: 0, available: 0 },
    pricing = {},
    validation = {},
    draft = {},
    proposals = [],
    mediaCandidates = [],
    sourceHeaders = [],
    sourceCells = [],
    accounts = [],
    selectedAccountId = null,
    flags = {},
    canEdit = false,
    canRunAi = false,
    canApprove = false,
    capabilities = [],
    backUrl,
}) {
    const { flash = {} } = usePage().props
    const [actionFeedback, setActionFeedback] = useState(null)
    const [busy, setBusy] = useState(false)
    const [selectedFieldsByProposal, setSelectedFieldsByProposal] = useState({})
    const [staleConfirmByProposal, setStaleConfirmByProposal] = useState({})

    const { data, setData, put, processing, errors } = useForm({
        meli_account_id: selectedAccountId ?? '',
        commercial_title: draft.commercial_title || '',
        commercial_brand: draft.commercial_brand || '',
        candidate_manufacturer: draft.candidate_manufacturer || '',
        candidate_brand: draft.candidate_brand || '',
        verified_brand: draft.verified_brand || '',
        verified_manufacturer: draft.verified_manufacturer || '',
        commercial_mpn: draft.commercial_mpn || '',
        commercial_description: draft.commercial_description || '',
        universal_code: draft.universal_code || '',
        gtin_verified: Boolean(draft.gtin_verified),
        meli_category_id: draft.meli_category_id || '',
        meli_category_name: draft.meli_category_name || '',
        meli_category_path: draft.meli_category_path || '',
        commercial_status: draft.commercial_status === 'ready' ? 'in_review' : (draft.commercial_status || 'draft'),
    })

    const handleSubmit = (e) => {
        e.preventDefault()
        if (!canEdit) return
        put(`${baseUrl(branch)}/mercado-libre/${part.id}`)
    }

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
        const json = await res.json().catch(() => ({}))
        if (!res.ok) {
            const firstErr = json?.errors ? Object.values(json.errors).flat()[0] : null
            throw new Error(firstErr || json?.message || `Error HTTP ${res.status}`)
        }
        return json
    }

    const handleApproveDraft = async () => {
        if (!canApprove) return
        setBusy(true)
        setActionFeedback(null)
        try {
            const res = await postJson(`/mercado-libre/${part.id}/aprobar`, {
                meli_account_id: selectedAccountId || null,
            })
            setActionFeedback({
                type: 'success',
                text: `Ficha aprobada. Estado de elegibilidad: ${res.approval_status}.`,
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setActionFeedback({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const handleReviewProposal = async (proposal, approveSelected) => {
        if (!canEdit) return
        setBusy(true)
        setActionFeedback(null)
        const diffKeys = Object.keys(proposal.diff || {})
        const chosen = selectedFieldsByProposal[proposal.id] || diffKeys
        try {
            const res = await postJson(`/mercado-libre/${part.id}/propuestas/${proposal.id}/revisar`, {
                approved_fields: approveSelected ? chosen : [],
                rejected_fields: approveSelected ? diffKeys.filter((k) => !chosen.includes(k)) : diffKeys,
                confirm_stale_override: Boolean(staleConfirmByProposal[proposal.id]),
            })
            setActionFeedback({
                type: 'success',
                text: approveSelected
                    ? `Propuesta aplicada (${(res.applied_fields || []).length} campo(s) aplicados, ${(res.skipped_approved_fields || []).length} omitido(s) por protección de datos aprobados).`
                    : 'Propuesta rechazada.',
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setActionFeedback({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const selectedAccount = accounts.find((a) => a.id === selectedAccountId)

    return (
        <Layout branch={branch} capabilities={capabilities} title={`Ficha ML · ${part.code}`}>
            <Head title={`Ficha ML ${part.code} · Autopartes ${branch?.name || ''}`} />

            <div className="space-y-5">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <Link href={backUrl} className="text-xs font-medium text-indigo-600 hover:underline dark:text-indigo-400">
                            ← Volver al panel Mercado Libre
                        </Link>
                        <h1 className="mt-1 text-xl font-bold text-slate-900 dark:text-white">
                            Ficha comercial · {part.code}
                        </h1>
                        <p className="text-xs text-slate-500 dark:text-neutral-400">
                            {selectedAccount ? `Cuenta ML: ${selectedAccount.nickname}` : `Ficha base de sucursal ${branch?.code}`}
                            {` · Versión borrador v${draft.draft_version || 1}`}
                            {part.source_file_name ? ` · Origen Excel: ${part.source_file_name} (fila #${part.source_row_number})` : ''}
                        </p>
                    </div>
                    {canApprove && (
                        <button type="button" disabled={busy} onClick={handleApproveDraft} className={button}>
                            Aprobar ficha comercial
                        </button>
                    )}
                </div>

                {(flash?.success || actionFeedback) && (
                    <div className={`rounded-xl border px-4 py-3 text-sm ${
                        actionFeedback?.type === 'error'
                            ? 'border-red-200 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200'
                            : 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
                    }`}>
                        {actionFeedback?.text || flash.success}
                    </div>
                )}

                {/* Validación centralizada de elegibilidad (P1-01 / P1-04) */}
                <div className={card}>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Validación comercial centralizada</h2>
                        <div className="flex items-center gap-2 text-xs">
                            <span className="rounded bg-slate-100 px-2 py-0.5 font-medium text-slate-700 dark:bg-neutral-800 dark:text-neutral-300">
                                Elegibilidad: {validation.approval_status || 'unprepared'}
                            </span>
                            <span className="rounded bg-slate-100 px-2 py-0.5 font-medium text-slate-700 dark:bg-neutral-800 dark:text-neutral-300">
                                IA: {draft.ai_status || 'pending'}
                            </span>
                        </div>
                    </div>
                    {Array.isArray(validation.blocking_reasons) && validation.blocking_reasons.length > 0 ? (
                        <ul className="mt-2 list-disc pl-5 text-xs text-amber-800 dark:text-amber-300">
                            {validation.blocking_reasons.map((r, i) => <li key={i}>{r}</li>)}
                        </ul>
                    ) : (
                        <p className="mt-2 text-xs font-medium text-emerald-700 dark:text-emerald-300">
                            Cumple con todas las validaciones de elegibilidad comercial (publicación real disponible en Fase 3).
                        </p>
                    )}
                </div>

                {/* Stock y Precio (solo lectura) */}
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div className={card}>
                        <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Inventario físico real ({branch?.code})</h2>
                        <div className="mt-3 grid grid-cols-3 gap-3 text-center">
                            <div className="rounded-lg bg-slate-50 p-2.5 dark:bg-neutral-800">
                                <div className="text-[11px] text-slate-500">Físico</div>
                                <div className="text-lg font-bold">{stock.physical}</div>
                            </div>
                            <div className="rounded-lg bg-slate-50 p-2.5 dark:bg-neutral-800">
                                <div className="text-[11px] text-slate-500">Reservado</div>
                                <div className="text-lg font-bold text-amber-700">{stock.reserved}</div>
                            </div>
                            <div className="rounded-lg bg-slate-50 p-2.5 dark:bg-neutral-800">
                                <div className="text-[11px] text-slate-500">Disponible</div>
                                <div className="text-lg font-bold text-emerald-700">{stock.available}</div>
                            </div>
                        </div>
                    </div>

                    <div className={card}>
                        <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Precio comercial de sucursal</h2>
                        <div className="mt-3 flex items-baseline justify-between">
                            <div className="text-xl font-bold text-slate-900 dark:text-white">{formatMxn(pricing.sale_price_mxn)}</div>
                            <span className="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-neutral-800 dark:text-neutral-300">{pricing.price_status || 'unpriced'}</span>
                        </div>
                    </div>
                </div>

                {/* Propuestas IA / ChatGPT Plus con vista de diferencias */}
                {proposals.length > 0 && (
                    <div className={`${card} space-y-4`}>
                        <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Propuestas pendientes y vista de diferencias</h2>
                        {proposals.map((prop) => {
                            const diffEntries = Object.entries(prop.diff || {})
                            const selectedForProp = selectedFieldsByProposal[prop.id] || diffEntries.map(([k]) => k)
                            return (
                                <div key={prop.id} className="rounded-lg border border-slate-200 p-3 dark:border-neutral-700">
                                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                                        <div className="font-semibold">
                                            Propuesta #{prop.id} · Origen: {prop.source_type} · Estado: {prop.status}
                                            {prop.batch_token ? ` · Lote ${prop.batch_token}` : ''}
                                        </div>
                                    </div>
                                    {Array.isArray(prop.warnings) && prop.warnings.length > 0 && (
                                        <ul className="mt-2 list-disc pl-4 text-xs text-amber-700 dark:text-amber-300">
                                            {prop.warnings.map((w, idx) => <li key={idx}>{w}</li>)}
                                        </ul>
                                    )}
                                    <div className="mt-2 overflow-x-auto">
                                        <table className="min-w-full divide-y divide-slate-200 text-xs dark:divide-neutral-800">
                                            <thead>
                                                <tr className="text-left text-[11px] text-slate-500">
                                                    <th className="py-1 pr-2">Aplicar</th>
                                                    <th className="py-1 pr-2">Campo</th>
                                                    <th className="py-1 pr-2">Original</th>
                                                    <th className="py-1 pr-2">Actual</th>
                                                    <th className="py-1 pr-2">Propuesto</th>
                                                    <th className="py-1">Fuente</th>
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-slate-100 dark:divide-neutral-800">
                                                {diffEntries.map(([key, row]) => (
                                                    <tr key={key}>
                                                        <td className="py-1 pr-2">
                                                            <input
                                                                type="checkbox"
                                                                checked={selectedForProp.includes(key)}
                                                                onChange={(e) => {
                                                                    const next = e.target.checked
                                                                        ? Array.from(new Set([...selectedForProp, key]))
                                                                        : selectedForProp.filter((k) => k !== key)
                                                                    setSelectedFieldsByProposal((prev) => ({ ...prev, [prop.id]: next }))
                                                                }}
                                                            />
                                                        </td>
                                                        <td className="py-1 pr-2 font-mono">{key}</td>
                                                        <td className="py-1 pr-2 text-slate-500">{row.original || '—'}</td>
                                                        <td className="py-1 pr-2">{row.current || '—'}</td>
                                                        <td className="py-1 pr-2 font-medium text-indigo-700 dark:text-indigo-300">{row.proposed || '—'}</td>
                                                        <td className="py-1 text-[11px] text-slate-500">{row.source || '—'}</td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                    {canEdit && (prop.status === 'pending_review' || prop.status === 'stale') && (
                                        <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                                            {prop.status === 'stale' ? (
                                                <label className="flex items-center gap-1.5 text-xs text-amber-800 dark:text-amber-300">
                                                    <input
                                                        type="checkbox"
                                                        checked={Boolean(staleConfirmByProposal[prop.id])}
                                                        onChange={(e) => setStaleConfirmByProposal((prev) => ({ ...prev, [prop.id]: e.target.checked }))}
                                                    />
                                                    Confirmo que revisé los cambios concurrentes
                                                </label>
                                            ) : <span />}
                                            <div className="flex gap-2">
                                                <button type="button" disabled={busy} onClick={() => handleReviewProposal(prop, false)} className={secondaryButton}>Rechazar</button>
                                                <button type="button" disabled={busy} onClick={() => handleReviewProposal(prop, true)} className={button}>Aplicar campos seleccionados</button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            )
                        })}
                    </div>
                )}

                {/* Formulario editable (P1-01, P1-02, P1-03) */}
                <form onSubmit={handleSubmit} className={`${card} space-y-4`}>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Información comercial para Mercado Libre</h2>

                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div className="md:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">
                                Título comercial ({data.commercial_title.length}/120 · recomendado ML ≤ 60)
                            </label>
                            <input type="text" maxLength={120} disabled={!canEdit} value={data.commercial_title} onChange={(e) => setData('commercial_title', e.target.value)} className={`${field} w-full`} />
                            {errors.commercial_title && <p className="mt-1 text-xs text-red-600">{errors.commercial_title}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-500">Proveedor documental (Excel · solo lectura)</label>
                            <input type="text" disabled value={draft.documental_vendor || '—'} className={`${field} w-full bg-slate-50`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">MFG Part Number</label>
                            <input type="text" maxLength={120} disabled={!canEdit} value={data.commercial_mpn} onChange={(e) => setData('commercial_mpn', e.target.value)} className={`${field} w-full`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Fabricante candidato</label>
                            <input type="text" maxLength={120} disabled={!canEdit} value={data.candidate_manufacturer} onChange={(e) => setData('candidate_manufacturer', e.target.value)} className={`${field} w-full`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Marca candidata</label>
                            <input type="text" maxLength={120} disabled={!canEdit} value={data.candidate_brand} onChange={(e) => setData('candidate_brand', e.target.value)} className={`${field} w-full`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Marca comercial</label>
                            <input type="text" maxLength={120} disabled={!canEdit} value={data.commercial_brand} onChange={(e) => setData('commercial_brand', e.target.value)} className={`${field} w-full`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Marca verificada (evidencia)</label>
                            <input type="text" maxLength={120} disabled={!canEdit} value={data.verified_brand} onChange={(e) => setData('verified_brand', e.target.value)} className={`${field} w-full`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">
                                Código universal GTIN/UPC/EAN (validación GS1 · tipo: {draft.gtin_type || 'none'})
                            </label>
                            <input type="text" maxLength={64} disabled={!canEdit} value={data.universal_code} onChange={(e) => setData('universal_code', e.target.value)} placeholder="Solo GTIN numérico con dígito de control válido" className={`${field} w-full font-mono`} />
                            {errors.universal_code && <p className="mt-1 text-xs text-red-600">{errors.universal_code}</p>}
                            <label className="mt-1.5 flex items-center gap-1.5 text-xs text-slate-600 dark:text-neutral-400">
                                <input type="checkbox" disabled={!canEdit} checked={data.gtin_verified} onChange={(e) => setData('gtin_verified', e.target.checked)} />
                                Confirmo correspondencia del GTIN con el producto físico
                            </label>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Estado de trabajo manual</label>
                            <select disabled={!canEdit} value={data.commercial_status} onChange={(e) => setData('commercial_status', e.target.value)} className={`${field} w-full`}>
                                <option value="draft">Borrador</option>
                                <option value="in_review">En revisión</option>
                                <option value="blocked">Bloqueado</option>
                            </select>
                            <p className="mt-1 text-[11px] text-slate-500">El estado publicable solo puede asignarse mediante el botón «Aprobar ficha comercial».</p>
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">ID Categoría Mercado Libre</label>
                            <input type="text" maxLength={32} disabled={!canEdit} value={data.meli_category_id} onChange={(e) => setData('meli_category_id', e.target.value)} className={`${field} w-full font-mono`} />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Nombre de categoría ML</label>
                            <input type="text" maxLength={160} disabled={!canEdit} value={data.meli_category_name} onChange={(e) => setData('meli_category_name', e.target.value)} className={`${field} w-full`} />
                        </div>

                        <div className="md:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Descripción comercial</label>
                            <textarea rows={5} disabled={!canEdit} value={data.commercial_description} onChange={(e) => setData('commercial_description', e.target.value)} className={`${field} w-full`} />
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-4 dark:border-neutral-700">
                        <Link href={backUrl} className={secondaryButton}>Cancelar</Link>
                        {canEdit && (
                            <button type="submit" disabled={processing} className={button}>
                                {processing ? 'Guardando...' : 'Guardar información comercial'}
                            </button>
                        )}
                    </div>
                </form>

                {/* Candidatos de fotografías (Paso 2.7 · solo referencia, sin descarga ni subida) */}
                <div className={card}>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Candidatos de fotografías (preparación Fase 3)</h2>
                    <p className="mt-0.5 text-xs text-slate-500">Solo registro de referencias y estado de revisión. No se descargan URLs ni se cargan imágenes a Mercado Libre en Fase 2.</p>
                    {mediaCandidates.length > 0 ? (
                        <ul className="mt-2 space-y-1 text-xs">
                            {mediaCandidates.map((c) => (
                                <li key={c.id} className="rounded border border-slate-200 px-3 py-1.5 dark:border-neutral-700">
                                    <span className="font-semibold">[{c.source_type}]</span> {c.source_label || c.source_url} — <span className="text-slate-500">{c.review_status}</span>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="mt-2 text-xs text-slate-400">Sin candidatos de fotografías registrados todavía.</p>
                    )}
                </div>

                {/* Acciones reservadas para Fase 3 */}
                <div className={card}>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Fotografías y publicación real (Fase 3 · deshabilitadas)</h2>
                    <div className="mt-3 flex flex-wrap gap-2">
                        {[
                            'Tomar fotografías desde celular (Fase 3)',
                            'Pegar imágenes desde portapapeles (Fase 3)',
                            'Normalizar y subir a Mercado Libre (Fase 3)',
                            'Vista previa de publicación (Fase 3)',
                            'Publicar individualmente (Fase 3)',
                        ].map((label) => (
                            <button key={label} type="button" disabled className="cursor-not-allowed rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-500">
                                {label}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Referencia inmutable de las 21 columnas del Excel original */}
                <div className={card}>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Referencia inmutable del Excel original (21 columnas)</h2>
                    {sourceHeaders.length > 0 && sourceCells.length > 0 ? (
                        <div className="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
                            {sourceHeaders.map((header, index) => {
                                const cell = sourceCells[index]
                                const display = cell?.display ?? (cell?.value !== null && cell?.value !== undefined ? String(cell.value) : '—')
                                return (
                                    <div key={header} className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-800/60">
                                        <div className="font-semibold text-slate-600 dark:text-neutral-400">{header}</div>
                                        <div className="mt-0.5 break-words text-slate-900 dark:text-white">{display || '—'}</div>
                                    </div>
                                )
                            })}
                        </div>
                    ) : (
                        <p className="mt-2 text-xs text-slate-500">Sin fila origen de Excel asociada.</p>
                    )}
                </div>
            </div>
        </Layout>
    )
}
