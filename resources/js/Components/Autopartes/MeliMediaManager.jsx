import { useCallback, useEffect, useState } from 'react'
import { router } from '@inertiajs/react'
import { normalizeImageInBrowser } from '@/lib/autopartesImageNormalizer'
import { baseUrl, button, card, field, secondaryButton } from '@/Pages/Autopartes/Layout'

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
}

const APPROVAL_LABELS = {
    no_photos: 'Sin fotografías',
    candidates_found: 'Candidatos encontrados',
    pending_review: 'Pendiente de revisión',
    identity_unconfirmed: 'Identidad no confirmada',
    rights_pending: 'Derechos de uso pendientes',
    approved: 'Aprobada',
    pending_upload: 'Pendiente de carga',
    uploaded: 'Cargada en ML',
    error: 'Error',
    rejected: 'Rechazada',
}

export default function MeliMediaManager({
    branch,
    part,
    draft,
    mediaCandidates = [],
    selectedAccountId = null,
    flags = {},
    canManageMedia = false,
    canApproveMedia = false,
    canUploadMedia = false,
}) {
    const [staged, setStaged] = useState([])
    const [shotType, setShotType] = useState('product')
    const [manualUrl, setManualUrl] = useState('')
    const [manualSource, setManualSource] = useState('')
    const [manualAuth, setManualAuth] = useState('pending')
    const [manualRights, setManualRights] = useState('')
    const [assistedLinks, setAssistedLinks] = useState([])
    const [busy, setBusy] = useState(false)
    const [message, setMessage] = useState(null)

    const managerEnabled = Boolean(flags.media_manager_enabled)
    const uploadEnabled = Boolean(flags.media_upload_enabled) && canUploadMedia && Boolean(selectedAccountId)

    const processFiles = useCallback(async (fileList, sourceType) => {
        const files = Array.from(fileList || []).filter((f) => f && f.type.startsWith('image/'))
        if (files.length === 0) return

        setMessage(null)
        const nextItems = []
        for (const file of files) {
            try {
                const norm = await normalizeImageInBrowser(file, {
                    targetSize: flags.media_target_size || 1200,
                    minDimension: flags.media_min_dimension || 500,
                })
                if (!norm.ok) {
                    setMessage({ type: 'error', text: `${file.name || 'Imagen'}: ${norm.error}` })
                    continue
                }
                nextItems.push({
                    id: `${norm.sha256}-${Date.now()}-${Math.random()}`,
                    sha256: norm.sha256,
                    blob: norm.blob,
                    previewUrl: norm.previewUrl,
                    width: norm.width,
                    height: norm.height,
                    sizeBytes: norm.sizeBytes,
                    sourceType,
                    shotType,
                    name: file.name || `${part.code}.jpg`,
                })
            } catch (err) {
                setMessage({ type: 'error', text: err.message || 'No se pudo normalizar la imagen en el navegador.' })
            }
        }

        if (nextItems.length > 0) {
            setStaged((prev) => {
                const knownHashes = new Set([
                    ...prev.map((p) => p.sha256),
                    ...mediaCandidates.map((c) => c.sha256).filter(Boolean),
                ])
                const unique = []
                for (const item of nextItems) {
                    if (knownHashes.has(item.sha256)) {
                        setMessage({ type: 'warning', text: `Imagen duplicada omitida (SHA-256 ${item.sha256.slice(0, 10)}).` })
                        URL.revokeObjectURL(item.previewUrl)
                        continue
                    }
                    knownHashes.add(item.sha256)
                    unique.push(item)
                }
                return [...prev, ...unique]
            })
        }
    }, [flags.media_min_dimension, flags.media_target_size, mediaCandidates, part.code, shotType])

    // PASO 3.4: Soporte global Ctrl+V para pegar imágenes del portapapeles
    useEffect(() => {
        if (!managerEnabled || !canManageMedia) return undefined
        const onPaste = (e) => {
            const items = Array.from(e.clipboardData?.items || [])
            const imageFiles = items
                .filter((i) => i.type && i.type.startsWith('image/'))
                .map((i) => i.getAsFile())
                .filter(Boolean)
            if (imageFiles.length > 0) {
                e.preventDefault()
                processFiles(imageFiles, 'clipboard_paste')
            }
        }
        window.addEventListener('paste', onPaste)
        return () => window.removeEventListener('paste', onPaste)
    }, [canManageMedia, managerEnabled, processFiles])

    const postJson = async (path, body, method = 'POST') => {
        const res = await fetch(`${baseUrl(branch)}${path}`, {
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: method === 'DELETE' ? undefined : JSON.stringify(body),
        })
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null
            throw new Error(firstErr || data?.message || `Error HTTP ${res.status}`)
        }
        return data
    }

    const handleSearchCandidates = async () => {
        setBusy(true)
        setMessage(null)
        try {
            const res = await postJson('/mercado-libre/fotos/buscar', {
                part_ids: [part.id],
                meli_account_id: selectedAccountId || null,
            })
            const first = res.results?.[0]
            if (first?.assisted_search_links) {
                setAssistedLinks(first.assisted_search_links)
            }
            setMessage({
                type: 'success',
                text: `Búsqueda completada: ${first?.exact_matches || 0} coincidencia(s) exacta(s), ${first?.unconfirmed_matches || 0} por confirmar.`,
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setMessage({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const handleRegisterUrl = async (e) => {
        e.preventDefault()
        if (!manualUrl.trim()) return
        setBusy(true)
        setMessage(null)
        try {
            await postJson(`/mercado-libre/${part.id}/fotos/url`, {
                url: manualUrl.trim(),
                source_label: manualSource.trim(),
                authorization_status: manualAuth,
                rights_evidence: manualRights.trim() || null,
                meli_account_id: selectedAccountId || null,
            })
            setManualUrl('')
            setManualSource('')
            setManualRights('')
            setMessage({ type: 'success', text: 'URL validada contra SSRF y registrada como candidato.' })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setMessage({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const handleUploadStaged = async (item) => {
        if (!uploadEnabled) return
        setBusy(true)
        setMessage(null)
        try {
            const form = new FormData()
            form.append('meli_account_id', String(selectedAccountId))
            form.append('source_type', item.sourceType)
            form.append('shot_type', item.shotType)
            form.append('source_label', `Fotografía propia (${item.shotType})`)
            form.append('file', item.blob, item.name)

            const res = await fetch(`${baseUrl(branch)}/mercado-libre/${part.id}/fotos/cargar`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: form,
            })
            const data = await res.json().catch(() => ({}))
            if (!res.ok) {
                const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null
                throw new Error(firstErr || data?.message || `Error HTTP ${res.status}`)
            }
            URL.revokeObjectURL(item.previewUrl)
            setStaged((prev) => prev.filter((x) => x.id !== item.id))
            setMessage({ type: 'success', text: `Fotografía cargada a Mercado Libre (picture_id: ${data.candidate?.picture_id}).` })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setMessage({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const handleCandidateAction = async (candidate, action) => {
        setBusy(true)
        setMessage(null)
        try {
            if (action === 'approve') {
                await postJson(`/mercado-libre/${part.id}/fotos/${candidate.id}/aprobar`, {})
            } else if (action === 'reject') {
                await postJson(`/mercado-libre/${part.id}/fotos/${candidate.id}/rechazar`, { reason: 'Rechazada por operador' })
            } else if (action === 'primary') {
                await postJson(`/mercado-libre/${part.id}/fotos/${candidate.id}/principal`, {})
            } else if (action === 'delete') {
                await postJson(`/mercado-libre/${part.id}/fotos/${candidate.id}`, {}, 'DELETE')
            } else if (action === 'upload') {
                await postJson(`/mercado-libre/${part.id}/fotos/cargar`, {
                    meli_account_id: selectedAccountId,
                    candidate_id: candidate.id,
                })
            }
            router.reload({ preserveScroll: true })
        } catch (err) {
            setMessage({ type: 'error', text: err.message })
        } finally {
            setBusy(false)
        }
    }

    const assistedQuery = encodeURIComponent([draft?.verified_brand || draft?.candidate_brand || '', draft?.commercial_mpn || part.manufacturer_part_number || part.code].filter(Boolean).join(' '))

    return (
        <div id="fotos" className={`${card} space-y-4`}>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">
                        Motor inteligente de fotografías ($0 USD · sin almacenamiento permanente en Plesk)
                    </h2>
                    <p className="text-xs text-slate-500">
                        Normalización en navegador ({flags.media_target_size || 1200}×{flags.media_target_size || 1200} sin deformación) · Ctrl+V portapapeles · cámara móvil · catálogo ML.
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <button
                        type="button"
                        disabled={!managerEnabled || !canManageMedia || busy}
                        onClick={handleSearchCandidates}
                        className={secondaryButton}
                    >
                        Buscar candidatos (Catálogo ML)
                    </button>
                    <a
                        href={`https://www.google.com/search?tbm=isch&q=${assistedQuery}`}
                        target="_blank"
                        rel="noopener noreferrer"
                        className={secondaryButton}
                        title="Búsqueda manual asistida en nueva pestaña (sin scraping)"
                    >
                        Buscar en Internet (asistido) ↗
                    </a>
                </div>
            </div>

            {!managerEnabled && (
                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/30 dark:text-amber-200">
                    El gestor local de fotografías está deshabilitado (`AUTOPARTES_MELI_MEDIA_MANAGER_ENABLED=false`).
                </div>
            )}

            <div className="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[11px] text-slate-600 dark:border-neutral-700 dark:bg-neutral-800/60 dark:text-neutral-300">
                <strong>Transparencia de almacenamiento:</strong> Las fotografías tomadas desde celular o pegadas por portapapeles permanecen únicamente en la sesión activa del navegador hasta que se carguen a Mercado Libre (<code>POST /pictures/items/upload</code>). No se guardan originales permanentemente en Plesk.
            </div>

            {message && (
                <div className={`rounded-lg border px-3 py-2 text-xs ${
                    message.type === 'error'
                        ? 'border-red-200 bg-red-50 text-red-900'
                        : message.type === 'warning'
                            ? 'border-amber-200 bg-amber-50 text-amber-900'
                            : 'border-emerald-200 bg-emerald-50 text-emerald-900'
                }`}>
                    {message.text}
                </div>
            )}

            {assistedLinks.length > 0 && (
                <div className="flex flex-wrap gap-2 text-xs">
                    {assistedLinks.map((lnk) => (
                        <a key={lnk.url} href={lnk.url} target="_blank" rel="noopener noreferrer" className="text-indigo-600 underline">
                            {lnk.label} ↗
                        </a>
                    ))}
                </div>
            )}

            {/* Zona de captura móvil, portapapeles y arrastrar/soltar */}
            {managerEnabled && canManageMedia && (
                <div
                    onDragOver={(e) => e.preventDefault()}
                    onDrop={(e) => {
                        e.preventDefault()
                        processFiles(e.dataTransfer.files, 'file_upload')
                    }}
                    className="rounded-xl border-2 border-dashed border-slate-300 bg-slate-50/70 p-4 text-center dark:border-neutral-700 dark:bg-neutral-800/30"
                >
                    <div className="flex flex-wrap items-center justify-center gap-2 text-xs">
                        <select value={shotType} onChange={(e) => setShotType(e.target.value)} className={field} aria-label="Tipo de toma">
                            <option value="product">Toma: Producto</option>
                            <option value="label">Toma: Etiqueta</option>
                            <option value="packaging">Toma: Empaque</option>
                        </select>

                        <label className={`${button} cursor-pointer`}>
                            📷 Tomar foto (celular)
                            <input
                                type="file"
                                accept="image/*"
                                capture="environment"
                                className="hidden"
                                onChange={(e) => processFiles(e.target.files, 'camera_capture')}
                            />
                        </label>

                        <label className={`${secondaryButton} cursor-pointer`}>
                            📁 Seleccionar archivos
                            <input
                                type="file"
                                accept="image/jpeg,image/png,image/webp"
                                multiple
                                className="hidden"
                                onChange={(e) => processFiles(e.target.files, 'file_upload')}
                            />
                        </label>
                    </div>
                    <p className="mt-2 text-[11px] text-slate-500">
                        Arrastra imágenes aquí o presiona <kbd className="rounded border px-1">Ctrl+V</kbd> para pegar desde el portapapeles.
                    </p>
                </div>
            )}

            {/* Vista previa de staging en sesión (antes de subir a ML) */}
            {staged.length > 0 && (
                <div className="space-y-2">
                    <div className="text-xs font-semibold text-slate-700 dark:text-neutral-300">
                        Vista previa en sesión ({staged.length}) — normalizadas en navegador sin guardar en Plesk
                    </div>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {staged.map((item) => (
                            <div key={item.id} className="rounded-lg border border-slate-200 p-2 text-xs dark:border-neutral-700">
                                <img src={item.previewUrl} alt={item.name} className="h-36 w-full rounded bg-white object-contain" />
                                <div className="mt-1.5 flex items-center justify-between text-[11px] text-slate-500">
                                    <span>{item.width}×{item.height} · {Math.round(item.sizeBytes / 1024)} KB</span>
                                    <span>{item.shotType}</span>
                                </div>
                                <div className="mt-2 flex gap-1.5">
                                    <button
                                        type="button"
                                        disabled={!uploadEnabled || busy}
                                        onClick={() => handleUploadStaged(item)}
                                        title={uploadEnabled ? 'Cargar a Mercado Libre' : 'Requiere AUTOPARTES_MELI_MEDIA_UPLOAD_ENABLED, permiso upload y cuenta ML seleccionada'}
                                        className="flex-1 rounded bg-indigo-600 px-2 py-1 text-[11px] font-semibold text-white disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-500"
                                    >
                                        Cargar a ML
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => {
                                            URL.revokeObjectURL(item.previewUrl)
                                            setStaged((prev) => prev.filter((x) => x.id !== item.id))
                                        }}
                                        className="rounded border border-slate-300 px-2 py-1 text-[11px]"
                                    >
                                        Quitar
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>
                </div>
            )}

            {/* Pegar URL externa autorizada (validada anti-SSRF) */}
            {managerEnabled && canManageMedia && (
                <form onSubmit={handleRegisterUrl} className="grid grid-cols-1 gap-2 rounded-lg border border-slate-200 p-3 text-xs md:grid-cols-4 dark:border-neutral-700">
                    <input
                        type="url"
                        value={manualUrl}
                        onChange={(e) => setManualUrl(e.target.value)}
                        placeholder="https://fabricante-autorizado.../imagen.jpg"
                        className={`${field} md:col-span-2`}
                    />
                    <input
                        type="text"
                        value={manualSource}
                        onChange={(e) => setManualSource(e.target.value)}
                        placeholder="Fuente / Fabricante"
                        className={field}
                    />
                    <select value={manualAuth} onChange={(e) => setManualAuth(e.target.value)} className={field}>
                        <option value="pending">Derechos pendientes</option>
                        <option value="authorized">Derechos autorizados</option>
                    </select>
                    <input
                        type="text"
                        value={manualRights}
                        onChange={(e) => setManualRights(e.target.value)}
                        placeholder="Evidencia de autorización de uso (opcional)"
                        className={`${field} md:col-span-3`}
                    />
                    <button type="submit" disabled={busy || !manualUrl.trim()} className={secondaryButton}>
                        Registrar URL
                    </button>
                </form>
            )}

            {/* Lista de candidatos y fotografías cargadas */}
            {mediaCandidates.length > 0 ? (
                <div className="space-y-2">
                    {mediaCandidates.map((c) => (
                        <div key={c.id} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 p-2.5 text-xs dark:border-neutral-700">
                            <div className="flex items-center gap-3">
                                {c.secure_url ? (
                                    <img src={c.secure_url} alt={c.source_label || part.code} className="h-12 w-12 rounded border bg-white object-contain" />
                                ) : (
                                    <div className="flex h-12 w-12 items-center justify-center rounded border border-dashed text-[10px] text-slate-400">
                                        URL ext.
                                    </div>
                                )}
                                <div>
                                    <div className="font-semibold text-slate-900 dark:text-white">
                                        [{c.source_type}] {c.source_label || 'Referencia'}
                                        {c.is_primary && <span className="ml-1.5 rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] text-indigo-800">Principal</span>}
                                    </div>
                                    <div className="text-[11px] text-slate-500">
                                        Estado: <strong>{APPROVAL_LABELS[c.approval_status] || c.approval_status}</strong>
                                        {` · Derechos: ${c.authorization_status}`}
                                        {c.picture_id ? ` · ML ID: ${c.picture_id}` : ''}
                                    </div>
                                    {c.last_error && <div className="text-[11px] text-red-600">{c.last_error}</div>}
                                </div>
                            </div>

                            <div className="flex flex-wrap gap-1.5">
                                {canApproveMedia && c.approval_status !== 'uploaded' && c.approval_status !== 'approved' && (
                                    <button type="button" disabled={busy} onClick={() => handleCandidateAction(c, 'approve')} className="rounded bg-emerald-600 px-2 py-1 text-[11px] font-semibold text-white">
                                        Aprobar
                                    </button>
                                )}
                                {canManageMedia && !c.is_primary && (c.approval_status === 'approved' || c.approval_status === 'uploaded') && (
                                    <button type="button" disabled={busy} onClick={() => handleCandidateAction(c, 'primary')} className={secondaryButton}>
                                        Principal
                                    </button>
                                )}
                                {uploadEnabled && c.approval_status === 'approved' && !c.picture_id && (
                                    <button type="button" disabled={busy} onClick={() => handleCandidateAction(c, 'upload')} className="rounded bg-indigo-600 px-2 py-1 text-[11px] font-semibold text-white">
                                        Cargar a ML
                                    </button>
                                )}
                                {(canApproveMedia || canManageMedia) && c.approval_status !== 'rejected' && (
                                    <button type="button" disabled={busy} onClick={() => handleCandidateAction(c, 'reject')} className="rounded border border-amber-300 px-2 py-1 text-[11px] text-amber-800">
                                        Rechazar
                                    </button>
                                )}
                                {canManageMedia && (
                                    <button type="button" disabled={busy} onClick={() => handleCandidateAction(c, 'delete')} className="rounded border border-red-300 px-2 py-1 text-[11px] text-red-700">
                                        Eliminar
                                    </button>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            ) : (
                <p className="text-xs text-slate-400">Sin fotografías ni candidatos registrados todavía.</p>
            )}
        </div>
    )
}
