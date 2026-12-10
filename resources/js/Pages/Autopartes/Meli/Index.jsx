import { useMemo, useState } from 'react'
import { Head, Link, router, usePage } from '@inertiajs/react'
import Layout, { Pagination, baseUrl, button, card, field, secondaryButton } from '../Layout'
import MeliOrdersPanel from '@/Components/Autopartes/MeliOrdersPanel'

function formatMxn(value) {
    if (value === null || value === undefined || value === '') return 'Sin precio'
    const num = Number(value)
    if (Number.isNaN(num)) return 'Sin precio'
    return num.toLocaleString('es-MX', { style: 'currency', currency: 'MXN' })
}

function csrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
}

const STATUS_TABS = [
    { key: 'all', label: 'Todos', countKey: 'scoped_total' },
    { key: 'categorized', label: 'Categorizados', countKey: 'categorized' },
    { key: 'pending_category', label: 'Pend. categorizar', countKey: 'pending_category' },
    { key: 'pending_media', label: 'Pend. fotografías', countKey: 'pending_media' },
    { key: 'pending_price', label: 'Pend. precio', countKey: 'pending_price' },
    { key: 'ready', label: 'Listos para publicar', countKey: 'ready' },
    { key: 'published', label: 'Publicados', countKey: 'published' },
    { key: 'error', label: 'Historial de errores', countKey: 'error' },
]

function AiStatusBadge({ status }) {
    const map = {
        pending: { label: 'Pendiente', cls: 'bg-slate-100 text-slate-700 dark:bg-neutral-800 dark:text-neutral-300' },
        investigating: { label: 'Investigando', cls: 'bg-indigo-100 text-indigo-800 dark:bg-indigo-950 dark:text-indigo-200' },
        prepared: { label: 'Preparado', cls: 'bg-sky-100 text-sky-900 dark:bg-sky-950 dark:text-sky-200' },
        needs_review: { label: 'Requiere revisión', cls: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200' },
        approved: { label: 'Aprobado', cls: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200' },
        insufficient_info: { label: 'Info insuficiente', cls: 'bg-orange-100 text-orange-900 dark:bg-orange-950 dark:text-orange-200' },
        quota_exhausted: { label: 'Cuota agotada', cls: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200' },
        error: { label: 'Error', cls: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200' },
    }
    const item = map[status] || map.pending
    return <span className={`inline-block rounded px-2 py-0.5 text-[11px] font-medium ${item.cls}`}>{item.label}</span>
}

function ApprovalBadge({ status }) {
    const map = {
        unprepared: { label: 'Sin preparar', cls: 'text-slate-500' },
        prepared: { label: 'Ficha preparada', cls: 'text-sky-700 dark:text-sky-300' },
        approved: { label: 'Ficha aprobada', cls: 'text-indigo-700 dark:text-indigo-300' },
        publishable: { label: 'Publicable', cls: 'text-emerald-700 dark:text-emerald-300 font-semibold' },
    }
    const item = map[status] || map.unprepared
    return <div className={`text-[10px] ${item.cls}`}>{item.label}</div>
}

function MediaBadge({ status, count }) {
    if (status === 'ready' && count > 0) {
        return <span className="inline-block rounded bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">{count} foto(s)</span>
    }
    if (status === 'error') {
        return <span className="inline-block rounded bg-red-100 px-2 py-0.5 text-xs font-medium text-red-900 dark:bg-red-950 dark:text-red-200">Error fotos</span>
    }
    return <span className="inline-block rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900 dark:bg-amber-950 dark:text-amber-200">Sin fotos</span>
}

function PublishBadge({ status, mlmId, lastError }) {
    if (status === 'published') {
        return <span className="inline-block rounded bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200">{mlmId || 'Publicado'}</span>
    }
    if (status === 'queued') {
        return <span className="inline-block rounded bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-900 dark:bg-indigo-950 dark:text-indigo-200">En cola</span>
    }
    if (status === 'error' || lastError) {
        return <span className="inline-block rounded bg-red-100 px-2 py-0.5 text-xs font-medium text-red-900 dark:bg-red-950 dark:text-red-200" title={lastError || 'Error'}>Error</span>
    }
    return <span className="inline-block rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-neutral-800 dark:text-neutral-300">Sin publicar</span>
}

function PriceStatusBadge({ status }) {
    const map = {
        approved: { label: 'Aprobado', cls: 'text-emerald-700 dark:text-emerald-300' },
        pending_approval: { label: 'Pend. aprobación', cls: 'text-amber-700 dark:text-amber-300' },
        unpriced: { label: 'Pend. precio', cls: 'text-red-700 dark:text-red-300' },
    }
    const item = map[status] || map.unpriced
    return <div className={`text-[11px] font-medium ${item.cls}`}>{item.label}</div>
}

export default function Index({
    branch,
    products,
    summary = {},
    usage = {},
    filters = {},
    accounts = [],
    selectedAccountId = null,
    flags = {},
    canEdit = false,
    canRunAi = false,
    canManageMedia = false,
    capabilities = [],
}) {
    const { flash = {} } = usePage().props
    const [searchText, setSearchText] = useState(filters.q || '')
    const [selectedIds, setSelectedIds] = useState([])
    const [busyAction, setBusyAction] = useState(null)
    const [feedback, setFeedback] = useState(null)

    // ChatGPT Plus Bridge modals
    const [exportModal, setExportModal] = useState(null)
    const [importOpen, setImportOpen] = useState(false)
    const [importFormat, setImportFormat] = useState('json')
    const [importPayload, setImportPayload] = useState('')
    const [copiedPrompt, setCopiedPrompt] = useState(false)
    const [mobileScanCode, setMobileScanCode] = useState('')
    const [mobileScanOpen, setMobileScanOpen] = useState(false)

    const rows = products?.data || []
    const pageIds = useMemo(() => rows.map((r) => r.id), [rows])
    const allPageSelected = pageIds.length > 0 && pageIds.every((id) => selectedIds.includes(id))

    const aiActionEnabled = Boolean(flags.ai_enabled) && canRunAi
    const catActionEnabled = Boolean(flags.categories_enabled) && canEdit && Boolean(selectedAccountId)
    const chatGptExportEnabled = Boolean(flags.chatgpt_bridge_enabled) && canRunAi
    const chatGptImportEnabled = Boolean(flags.chatgpt_bridge_enabled) && canEdit
    const mediaSearchEnabled = Boolean(flags.media_manager_enabled) && canManageMedia

    const navigate = (overrides = {}) => {
        const params = {
            q: searchText,
            stock_scope: filters.stock_scope || 'available',
            status_filter: filters.status_filter || 'all',
            meli_account_id: selectedAccountId || '',
            per_page: filters.per_page || 25,
            ...overrides,
        }
        Object.keys(params).forEach((k) => {
            if (params[k] === '' || params[k] === null || params[k] === undefined) {
                delete params[k]
            }
        })
        router.get(`${baseUrl(branch)}/mercado-libre`, params, {
            preserveState: true,
            replace: true,
        })
    }

    const handleSearchSubmit = (e) => {
        e.preventDefault()
        navigate({ q: searchText, page: 1 })
    }

    const toggleSelectAll = () => {
        if (allPageSelected) {
            setSelectedIds((prev) => prev.filter((id) => !pageIds.includes(id)))
        } else {
            setSelectedIds((prev) => Array.from(new Set([...prev, ...pageIds])))
        }
    }

    const toggleSelectRow = (id) => {
        setSelectedIds((prev) => (prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id]))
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
        const data = await res.json().catch(() => ({}))
        if (!res.ok) {
            const firstErr = data?.errors ? Object.values(data.errors).flat()[0] : null
            throw new Error(firstErr || data?.message || `Error HTTP ${res.status}`)
        }
        return data
    }

    const runEnrich = async (ids) => {
        if (!aiActionEnabled || ids.length === 0) return
        setBusyAction('ai')
        setFeedback(null)
        try {
            const data = await postJson('/mercado-libre/ia/preparar', {
                part_ids: ids.slice(0, 5),
                meli_account_id: selectedAccountId || null,
            })
            const stop = data?.result?.stopped_reason
            setFeedback({
                type: stop ? 'warning' : 'success',
                text: stop
                    ? `Lote detenido: ${stop}`
                    : `Propuestas IA generadas (${data?.result?.processed?.length || 0} producto(s)). Revise cada propuesta antes de aprobar.`,
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusyAction(null)
        }
    }

    const runCategorize = async (ids) => {
        if (!catActionEnabled || ids.length === 0) return
        setBusyAction('cat')
        setFeedback(null)
        try {
            const data = await postJson('/mercado-libre/categorias/predecir', {
                part_ids: ids.slice(0, 5),
                meli_account_id: selectedAccountId,
            })
            setFeedback({
                type: 'success',
                text: `Categorización consultada para ${data?.results?.length || 0} producto(s) desde Mercado Libre México.`,
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusyAction(null)
        }
    }

    const runExportChatGpt = async (ids) => {
        if (!chatGptExportEnabled || ids.length === 0) return
        setBusyAction('export')
        setFeedback(null)
        try {
            const data = await postJson('/mercado-libre/chatgpt/exportar', {
                part_ids: ids.slice(0, 5),
                meli_account_id: selectedAccountId || null,
            })
            setExportModal(data.export)
            setCopiedPrompt(false)
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusyAction(null)
        }
    }

    const runImportChatGpt = async (e) => {
        e.preventDefault()
        if (!chatGptImportEnabled || !importPayload.trim()) return
        setBusyAction('import')
        setFeedback(null)
        try {
            const data = await postJson('/mercado-libre/chatgpt/importar', {
                format: importFormat,
                payload: importPayload,
                meli_account_id: selectedAccountId || null,
            })
            setImportOpen(false)
            setImportPayload('')
            setFeedback({
                type: 'success',
                text: `Importación validada (${data?.import?.proposals?.length || 0} propuesta(s) del lote ${data?.import?.batch_token}). Abra cada ficha para revisar diferencias y aprobar campos.`,
            })
            router.reload({ preserveScroll: true })
        } catch (err) {
            setFeedback({ type: 'error', text: err.message })
        } finally {
            setBusyAction(null)
        }
    }

    const downloadText = (filename, content, mime) => {
        const blob = new Blob([content], { type: mime })
        const url = URL.createObjectURL(blob)
        const a = document.createElement('a')
        a.href = url
        a.download = filename
        a.click()
        URL.revokeObjectURL(url)
    }

    return (
        <Layout branch={branch} capabilities={capabilities} title="Mercado Libre">
            <Head title={`Mercado Libre · Autopartes ${branch?.name || ''}`} />

            <div className="space-y-5">
                {/* Encabezado */}
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-xl font-bold text-slate-900 dark:text-white">
                                Autopartes Mercado Libre · {branch?.name}
                            </h1>
                            <span className="rounded-full bg-indigo-100 px-2.5 py-0.5 text-xs font-semibold text-indigo-800 dark:bg-indigo-950 dark:text-indigo-200">
                                Fase 2 · Motor IA gratuito
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-slate-600 dark:text-neutral-400">
                            Enriquecimiento comercial aislado con Groq ({flags.ai_groq_model || 'openai/gpt-oss-120b'}) y puente ChatGPT Plus. Stock en tiempo real vía <code>AutomotiveStockService</code>.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <select
                            aria-label="Cuenta de Mercado Libre"
                            value={selectedAccountId ?? ''}
                            onChange={(e) => navigate({ meli_account_id: e.target.value, page: 1 })}
                            className={field}
                        >
                            <option value="">Ficha base sucursal ({branch?.code})</option>
                            {accounts.map((acc) => (
                                <option key={acc.id} value={acc.id}>
                                    {acc.nickname} {acc.is_default ? '(Principal)' : ''}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>

                {/* Indicadores de cuota IA y política $0 USD */}
                <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
                    <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs dark:border-neutral-700 dark:bg-neutral-900">
                        <div className="font-semibold text-slate-700 dark:text-neutral-300">Consumo diario de solicitudes IA</div>
                        <div className="mt-1 text-base font-bold text-slate-900 dark:text-white">
                            {usage.daily_requests ?? 0} / {usage.daily_request_limit ?? 100} <span className="text-xs font-normal text-slate-500">({usage.minute_requests ?? 0}/{usage.minute_request_limit ?? 10} último min)</span>
                        </div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs dark:border-neutral-700 dark:bg-neutral-900">
                        <div className="font-semibold text-slate-700 dark:text-neutral-300">Consumo diario de tokens IA</div>
                        <div className="mt-1 text-base font-bold text-slate-900 dark:text-white">
                            {(usage.daily_tokens ?? 0).toLocaleString('es-MX')} / {(usage.daily_token_limit ?? 100000).toLocaleString('es-MX')}
                        </div>
                    </div>
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50/70 px-4 py-3 text-xs dark:border-emerald-800/60 dark:bg-emerald-950/30">
                        <div className="font-semibold text-emerald-900 dark:text-emerald-200">Política de presupuesto IA: $0.00 USD</div>
                        <div className="mt-1 text-[11px] text-emerald-800 dark:text-emerald-300">
                            {usage.budget_policy_note || 'Política interna configurada en $0.00 USD (no representa saldo verificado de cuenta externa).'}
                        </div>
                    </div>
                </div>

                {(flash?.success || feedback) && (
                    <div className={`rounded-xl border px-4 py-3 text-sm ${
                        feedback?.type === 'error'
                            ? 'border-red-200 bg-red-50 text-red-900 dark:border-red-800 dark:bg-red-950/40 dark:text-red-200'
                            : feedback?.type === 'warning'
                                ? 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200'
                                : 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
                    }`}>
                        {feedback?.text || flash.success}
                    </div>
                )}

                {/* KPIs */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-8">
                    <div className="rounded-xl border border-slate-200 bg-white p-3 dark:border-neutral-700 dark:bg-neutral-900">
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Con stock disp.</div>
                        <div className="mt-1 text-lg font-bold text-slate-900 dark:text-white">{summary.with_available_stock ?? 0}</div>
                        <div className="text-[11px] text-slate-400">de {summary.total_catalog ?? 0}</div>
                    </div>
                    {[
                        ['categorized', 'Categorizados', 'text-indigo-700 dark:text-indigo-300'],
                        ['pending_category', 'Pend. categorizar', 'text-amber-700 dark:text-amber-300'],
                        ['pending_media', 'Pend. fotos', 'text-amber-700 dark:text-amber-300'],
                        ['pending_price', 'Pend. precio', 'text-amber-700 dark:text-amber-300'],
                        ['ready', 'Publicables', 'text-emerald-700 dark:text-emerald-300'],
                        ['published', 'Publicados', 'text-emerald-700 dark:text-emerald-300'],
                        ['error', 'Errores', 'text-red-700 dark:text-red-300'],
                    ].map(([key, label, cls]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => navigate({ status_filter: key, page: 1 })}
                            className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-indigo-400 dark:border-neutral-700 dark:bg-neutral-900"
                        >
                            <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">{label}</div>
                            <div className={`mt-1 text-lg font-bold ${cls}`}>{summary[key] ?? 0}</div>
                        </button>
                    ))}
                </div>

                {/* Filtros y acciones en lote */}
                <div className={card}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <form onSubmit={handleSearchSubmit} className="flex flex-1 flex-wrap items-center gap-2">
                            <input
                                type="search"
                                value={searchText}
                                onChange={(e) => setSearchText(e.target.value)}
                                placeholder="Buscar por SKU, MFG Part #, marca, descripción, título o categoría..."
                                className={`${field} min-w-[260px] flex-1`}
                            />
                            <button type="submit" className={secondaryButton}>Buscar</button>
                            {filters.q && (
                                <button
                                    type="button"
                                    onClick={() => {
                                        setSearchText('')
                                        navigate({ q: '', page: 1 })
                                    }}
                                    className={secondaryButton}
                                >
                                    Limpiar
                                </button>
                            )}
                        </form>

                        <div className="flex flex-wrap items-center gap-2">
                            <div className="inline-flex rounded-lg border border-slate-300 bg-slate-50 p-0.5 text-xs dark:border-neutral-600 dark:bg-neutral-800">
                                <button
                                    type="button"
                                    onClick={() => navigate({ stock_scope: 'available', page: 1 })}
                                    className={`rounded-md px-3 py-1.5 font-medium transition ${
                                        (filters.stock_scope || 'available') === 'available'
                                            ? 'bg-indigo-600 text-white'
                                            : 'text-slate-700 hover:bg-slate-200 dark:text-neutral-300 dark:hover:bg-neutral-700'
                                    }`}
                                >
                                    Con stock disponible
                                </button>
                                <button
                                    type="button"
                                    onClick={() => navigate({ stock_scope: 'all', page: 1 })}
                                    className={`rounded-md px-3 py-1.5 font-medium transition ${
                                        filters.stock_scope === 'all'
                                            ? 'bg-indigo-600 text-white'
                                            : 'text-slate-700 hover:bg-slate-200 dark:text-neutral-300 dark:hover:bg-neutral-700'
                                    }`}
                                >
                                    Catálogo completo
                                </button>
                            </div>

                            <select
                                aria-label="Registros por página"
                                value={filters.per_page || 25}
                                onChange={(e) => navigate({ per_page: Number(e.target.value), page: 1 })}
                                className={field}
                            >
                                <option value={25}>25 / pág.</option>
                                <option value={50}>50 / pág.</option>
                                <option value={100}>100 / pág.</option>
                            </select>
                        </div>
                    </div>

                    {/* Pestañas de estado */}
                    <div className="mt-4 flex flex-wrap gap-1.5 border-t border-slate-200 pt-3 dark:border-neutral-700">
                        {STATUS_TABS.map((tab) => {
                            const active = (filters.status_filter || 'all') === tab.key
                            return (
                                <button
                                    key={tab.key}
                                    type="button"
                                    onClick={() => navigate({ status_filter: tab.key, page: 1 })}
                                    className={`inline-flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-xs font-medium transition ${
                                        active
                                            ? 'bg-indigo-600 text-white'
                                            : 'bg-slate-100 text-slate-700 hover:bg-slate-200 dark:bg-neutral-800 dark:text-neutral-300 dark:hover:bg-neutral-700'
                                    }`}
                                >
                                    <span>{tab.label}</span>
                                    <span className={`rounded-full px-1.5 py-0.5 text-[10px] ${active ? 'bg-indigo-500 text-white' : 'bg-white text-slate-600 dark:bg-neutral-900 dark:text-neutral-300'}`}>
                                        {summary[tab.countKey] ?? 0}
                                    </span>
                                </button>
                            )
                        })}
                    </div>

                    {/* Barra de acciones masivas Fase 2 (lote máx 5) + Fase 3 deshabilitada */}
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-800/50">
                        <div className="flex items-center gap-2 text-slate-700 dark:text-neutral-300">
                            <span className="font-semibold">
                                {selectedIds.length} seleccionado(s) {selectedIds.length > 5 ? '(máx. 5 por lote)' : ''}
                            </span>
                            {selectedIds.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => setSelectedIds([])}
                                    className="text-indigo-600 hover:underline dark:text-indigo-400"
                                >
                                    Limpiar
                                </button>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-1.5">
                            <button
                                type="button"
                                disabled={!aiActionEnabled || selectedIds.length === 0 || selectedIds.length > 5 || busyAction !== null}
                                onClick={() => runEnrich(selectedIds)}
                                title={aiActionEnabled ? 'Preparar lote con Groq gratuito (máx. 5)' : 'Requiere AUTOPARTES_MELI_AI_ENABLED y permiso automotive.meli.ai.run'}
                                className="rounded-md bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-500 dark:disabled:bg-neutral-800"
                            >
                                {busyAction === 'ai' ? 'Preparando...' : 'Preparar seleccionados (IA)'}
                            </button>
                            <button
                                type="button"
                                disabled={!catActionEnabled || selectedIds.length === 0 || selectedIds.length > 5 || busyAction !== null}
                                onClick={() => runCategorize(selectedIds)}
                                title={catActionEnabled ? 'Consultar predictor oficial ML (máx. 5)' : 'Requiere cuenta ML seleccionada y AUTOPARTES_MELI_CATEGORIES_ENABLED'}
                                className="rounded-md bg-sky-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-sky-700 disabled:cursor-not-allowed disabled:bg-slate-300 disabled:text-slate-500 dark:disabled:bg-neutral-800"
                            >
                                {busyAction === 'cat' ? 'Categorizando...' : 'Categorizar seleccionados'}
                            </button>
                            <button
                                type="button"
                                disabled={!chatGptExportEnabled || selectedIds.length === 0 || selectedIds.length > 5 || busyAction !== null}
                                onClick={() => runExportChatGpt(selectedIds)}
                                title="Exportar JSON, CSV y prompt sanitizado para ChatGPT Plus (máx. 5)"
                                className="rounded-md border border-indigo-300 bg-white px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:border-slate-200 disabled:text-slate-400 dark:border-indigo-800 dark:bg-neutral-900 dark:text-indigo-300"
                            >
                                Exportar a ChatGPT
                            </button>
                            <button
                                type="button"
                                disabled={!chatGptImportEnabled || busyAction !== null}
                                onClick={() => setImportOpen(true)}
                                title="Importar JSON o CSV devuelto por ChatGPT Plus"
                                className="rounded-md border border-emerald-300 bg-white px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-50 disabled:cursor-not-allowed disabled:border-slate-200 disabled:text-slate-400 dark:border-emerald-800 dark:bg-neutral-900 dark:text-emerald-300"
                            >
                                Importar de ChatGPT
                            </button>
                            <button
                                type="button"
                                disabled={!mediaSearchEnabled || selectedIds.length === 0 || selectedIds.length > 5 || busyAction !== null}
                                onClick={async () => {
                                    setBusyAction('media')
                                    setFeedback(null)
                                    try {
                                        const res = await postJson('/mercado-libre/fotos/buscar', {
                                            part_ids: selectedIds.slice(0, 5),
                                            meli_account_id: selectedAccountId || null,
                                        })
                                        setFeedback({ type: 'success', text: `Búsqueda de fotografías completada para ${res.results?.length || 0} autoparte(s).` })
                                        router.reload({ preserveScroll: true })
                                    } catch (err) {
                                        setFeedback({ type: 'error', text: err.message })
                                    } finally {
                                        setBusyAction(null)
                                    }
                                }}
                                title="Buscar candidatos de fotografías para seleccionados (máx. 5)"
                                className="rounded-md border border-sky-300 bg-white px-2.5 py-1 text-xs font-semibold text-sky-700 hover:bg-sky-50 disabled:cursor-not-allowed disabled:border-slate-200 disabled:text-slate-400 dark:border-sky-800 dark:bg-neutral-900 dark:text-sky-300"
                            >
                                Buscar fotos (lote)
                            </button>
                            <button
                                type="button"
                                disabled={!mediaSearchEnabled}
                                onClick={() => setMobileScanOpen(true)}
                                title="Flujo rápido de captura fotográfica desde celular (sin movimientos de inventario)"
                                className="rounded-md border border-indigo-300 bg-white px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:border-slate-200 disabled:text-slate-400 dark:border-indigo-800 dark:bg-neutral-900 dark:text-indigo-300"
                            >
                                📷 Captura móvil
                            </button>
                            <button
                                type="button"
                                disabled
                                title="Disponible en Fase 4 (Publicación masiva controlada)"
                                className="cursor-not-allowed rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-500"
                            >
                                Publicar seleccionados (Fase 4)
                            </button>
                        </div>
                    </div>
                </div>

                {/* Tabla comercial (16 columnas) */}
                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm dark:border-neutral-700 dark:bg-neutral-900">
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-left text-xs dark:divide-neutral-800">
                            <thead className="bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-600 dark:bg-neutral-800/80 dark:text-neutral-300">
                                <tr>
                                    <th className="px-3 py-2.5">
                                        <input type="checkbox" aria-label="Seleccionar página" checked={allPageSelected} onChange={toggleSelectAll} className="rounded border-slate-300 text-indigo-600" />
                                    </th>
                                    <th className="px-3 py-2.5">Fotografía</th>
                                    <th className="px-3 py-2.5">SKU</th>
                                    <th className="px-3 py-2.5">MFG Part #</th>
                                    <th className="px-3 py-2.5">Marca / Prov.</th>
                                    <th className="px-3 py-2.5">Descripción original</th>
                                    <th className="px-3 py-2.5">Título comercial</th>
                                    <th className="px-3 py-2.5">Categoría ML</th>
                                    <th className="px-3 py-2.5 text-right">Físico</th>
                                    <th className="px-3 py-2.5 text-right">Reserv.</th>
                                    <th className="px-3 py-2.5 text-right">Disp.</th>
                                    <th className="px-3 py-2.5 text-right">Precio venta</th>
                                    <th className="px-3 py-2.5">IA / Aprobación</th>
                                    <th className="px-3 py-2.5">Fotos</th>
                                    <th className="px-3 py-2.5">Publicación</th>
                                    <th className="px-3 py-2.5">Acciones</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200 dark:divide-neutral-800">
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={16} className="px-4 py-10 text-center text-sm text-slate-500 dark:text-neutral-400">
                                            No se encontraron autopartes con los filtros seleccionados.
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((row) => (
                                        <tr key={row.id} className="hover:bg-slate-50 dark:hover:bg-neutral-800/40">
                                            <td className="px-3 py-2.5 align-top">
                                                <input type="checkbox" aria-label={`Seleccionar ${row.code}`} checked={selectedIds.includes(row.id)} onChange={() => toggleSelectRow(row.id)} className="rounded border-slate-300 text-indigo-600" />
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                {row.primary_image_url ? (
                                                    <img src={row.primary_image_url} alt={row.commercial_title || row.code} className="h-10 w-10 rounded border border-slate-200 bg-white object-contain" />
                                                ) : (
                                                    <div className="flex h-10 w-10 items-center justify-center rounded border border-dashed border-slate-300 bg-slate-50 text-[10px] text-slate-400 dark:border-neutral-700 dark:bg-neutral-800">Sin foto</div>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top font-mono">
                                                <div className="font-semibold text-slate-900 dark:text-white">{row.code}</div>
                                                {row.is_pilot && (
                                                    <span className="mt-0.5 inline-block rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800 dark:bg-indigo-950 dark:text-indigo-200">Piloto</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top font-mono text-slate-700 dark:text-neutral-300">{row.mpn || '—'}</td>
                                            <td className="px-3 py-2.5 align-top text-slate-700 dark:text-neutral-300">
                                                {row.verified_brand ? (
                                                    <div className="font-semibold text-emerald-700 dark:text-emerald-300" title="Marca verificada">{row.verified_brand}</div>
                                                ) : row.brand ? (
                                                    <div>{row.brand}</div>
                                                ) : row.candidate_brand ? (
                                                    <div className="italic text-amber-700 dark:text-amber-300" title="Marca candidata">{row.candidate_brand} (cand.)</div>
                                                ) : (
                                                    <span className="text-slate-400">Sin marca</span>
                                                )}
                                                {row.documental_vendor && (
                                                    <div className="text-[10px] text-slate-400" title="Proveedor documental del Excel">Prov: {row.documental_vendor}</div>
                                                )}
                                            </td>
                                            <td className="max-w-[200px] px-3 py-2.5 align-top text-slate-600 dark:text-neutral-400">
                                                <div className="line-clamp-2" title={row.original_description || ''}>{row.original_description || '—'}</div>
                                            </td>
                                            <td className="max-w-[220px] px-3 py-2.5 align-top">
                                                {row.commercial_title ? (
                                                    <div className="line-clamp-2 font-medium text-slate-900 dark:text-white">{row.commercial_title}</div>
                                                ) : (
                                                    <span className="italic text-slate-400">Sin título comercial</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                {row.meli_category_id ? (
                                                    <div>
                                                        <div className="font-mono font-medium text-indigo-700 dark:text-indigo-300">{row.meli_category_id}</div>
                                                        {row.meli_category_name && <div className="max-w-[140px] truncate text-[11px] text-slate-500">{row.meli_category_name}</div>}
                                                    </div>
                                                ) : (
                                                    <span className="text-amber-700 dark:text-amber-300">Pendiente</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-right font-mono">{row.physical_stock}</td>
                                            <td className="px-3 py-2.5 align-top text-right font-mono text-slate-500">{row.reserved_stock}</td>
                                            <td className="px-3 py-2.5 align-top text-right font-mono font-bold">
                                                <span className={row.available_stock > 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-slate-400'}>{row.available_stock}</span>
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-right whitespace-nowrap">
                                                <div className="font-semibold text-slate-900 dark:text-white">{formatMxn(row.sale_price_mxn)}</div>
                                                <PriceStatusBadge status={row.price_status} />
                                            </td>
                                            <td className="px-3 py-2.5 align-top space-y-0.5">
                                                <AiStatusBadge status={row.ai_status} />
                                                <ApprovalBadge status={row.approval_status} />
                                                {row.pending_proposals_count > 0 && (
                                                    <div className="text-[10px] font-semibold text-indigo-600">{row.pending_proposals_count} propuesta(s)</div>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top"><MediaBadge status={row.media_status} count={row.media_count} /></td>
                                            <td className="px-3 py-2.5 align-top"><PublishBadge status={row.publish_status} mlmId={row.mlm_id} lastError={row.last_error} /></td>
                                            <td className="px-3 py-2.5 align-top">
                                                <div className="flex flex-wrap items-center gap-1">
                                                    <Link href={row.edit_url} className="rounded bg-indigo-600 px-2 py-1 text-[11px] font-semibold text-white hover:bg-indigo-700">
                                                        {row.pending_proposals_count > 0 ? 'Revisar' : (canEdit ? 'Editar' : 'Ver')}
                                                    </Link>
                                                    <button
                                                        type="button"
                                                        disabled={!aiActionEnabled || busyAction !== null}
                                                        onClick={() => runEnrich([row.id])}
                                                        title="Preparar o reintentar investigación con IA (Groq gratuito)"
                                                        className="rounded border border-indigo-300 px-1.5 py-1 text-[10px] font-medium text-indigo-700 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:border-slate-200 disabled:text-slate-400 dark:border-indigo-800 dark:text-indigo-300"
                                                    >
                                                        IA
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={!catActionEnabled || busyAction !== null}
                                                        onClick={() => runCategorize([row.id])}
                                                        title="Categorizar con Mercado Libre"
                                                        className="rounded border border-sky-300 px-1.5 py-1 text-[10px] font-medium text-sky-700 hover:bg-sky-50 disabled:cursor-not-allowed disabled:border-slate-200 disabled:text-slate-400 dark:border-sky-800 dark:text-sky-300"
                                                    >
                                                        Cat.
                                                    </button>
                                                    <Link
                                                        href={`${row.edit_url}#fotos`}
                                                        className="rounded border border-emerald-300 px-1.5 py-1 text-[10px] font-medium text-emerald-700 hover:bg-emerald-50 dark:border-emerald-800 dark:text-emerald-300"
                                                    >
                                                        Fotos
                                                    </Link>
                                                    <button type="button" disabled title="Publicar · Fase 4" className="cursor-not-allowed rounded border border-slate-200 px-1.5 py-1 text-[10px] text-slate-400 dark:border-neutral-700">Pub.</button>
                                                </div>
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="border-t border-slate-200 px-4 pb-4 dark:border-neutral-800">
                        <Pagination data={products} />
                    </div>
                </div>
            </div>

            {/* Modal Exportación ChatGPT Plus */}
            {exportModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <div className="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-xl bg-white p-5 shadow-xl dark:bg-neutral-900">
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-base font-bold text-slate-900 dark:text-white">Exportación a ChatGPT Plus · Lote {exportModal.batch_token}</h2>
                            <button type="button" onClick={() => setExportModal(null)} className={secondaryButton}>Cerrar</button>
                        </div>
                        <p className="mt-1 text-xs text-slate-500">
                            Payload sanitizado (sin costos, precios, stock ni credenciales). Copia el prompt en ChatGPT Plus y pega el JSON de respuesta en «Importar de ChatGPT».
                        </p>
                        <div className="mt-3 flex flex-wrap gap-2">
                            <button
                                type="button"
                                onClick={() => {
                                    navigator.clipboard?.writeText(exportModal.prompt)
                                    setCopiedPrompt(true)
                                }}
                                className={button}
                            >
                                {copiedPrompt ? '✓ Prompt copiado' : 'Copiar prompt'}
                            </button>
                            <button
                                type="button"
                                onClick={() => downloadText(`${exportModal.batch_token}.json`, JSON.stringify(exportModal.export_json, null, 2), 'application/json')}
                                className={secondaryButton}
                            >
                                Descargar JSON
                            </button>
                            <button
                                type="button"
                                onClick={() => downloadText(`${exportModal.batch_token}.csv`, exportModal.export_csv, 'text/csv;charset=utf-8')}
                                className={secondaryButton}
                            >
                                Descargar Excel (CSV)
                            </button>
                        </div>
                        <textarea readOnly rows={14} value={exportModal.prompt} className={`${field} mt-3 w-full font-mono text-xs`} />
                    </div>
                </div>
            )}

            {/* Modal Importación ChatGPT Plus */}
            {importOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <form onSubmit={runImportChatGpt} className="w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl dark:bg-neutral-900">
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-base font-bold text-slate-900 dark:text-white">Importar resultados de ChatGPT Plus</h2>
                            <button type="button" onClick={() => setImportOpen(false)} className={secondaryButton}>Cerrar</button>
                        </div>
                        <div className="mt-3 flex items-center gap-3 text-xs">
                            <label className="flex items-center gap-1">
                                <input type="radio" checked={importFormat === 'json'} onChange={() => setImportFormat('json')} /> JSON (contrato v2.0)
                            </label>
                            <label className="flex items-center gap-1">
                                <input type="radio" checked={importFormat === 'csv'} onChange={() => setImportFormat('csv')} /> CSV compatible con Excel
                            </label>
                        </div>
                        <textarea
                            rows={12}
                            value={importPayload}
                            onChange={(e) => setImportPayload(e.target.value)}
                            placeholder={importFormat === 'json' ? '{"contract_version":"2.0","batch_token":"CGPT-...","items":[...]}' : 'batch_token,automotive_part_id,code,...'}
                            className={`${field} mt-3 w-full font-mono text-xs`}
                        />
                        <div className="mt-4 flex justify-end gap-2">
                            <button type="button" onClick={() => setImportOpen(false)} className={secondaryButton}>Cancelar</button>
                            <button type="submit" disabled={busyAction !== null || !importPayload.trim()} className={button}>
                                {busyAction === 'import' ? 'Validando...' : 'Validar e importar propuestas'}
                            </button>
                        </div>
                    </form>
                </div>
            )}
            {/* Modal Captura rápida móvil por código de barras / MPN */}
            {mobileScanOpen && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
                    <form
                        onSubmit={async (e) => {
                            e.preventDefault()
                            if (!mobileScanCode.trim()) return
                            setBusyAction('lookup')
                            setFeedback(null)
                            try {
                                const res = await postJson('/mercado-libre/fotos/buscar-codigo', {
                                    code: mobileScanCode.trim(),
                                    meli_account_id: selectedAccountId || null,
                                })
                                if (res.matches?.length === 1) {
                                    router.visit(`${res.matches[0].edit_url}#fotos`)
                                } else if (res.matches?.length > 1) {
                                    setFeedback({ type: 'warning', text: `Código ambiguo (${res.matches.length} coincidencias). Seleccione la autoparte exacta en la tabla.` })
                                    setMobileScanOpen(false)
                                } else {
                                    setFeedback({ type: 'error', text: 'No se encontró ninguna autoparte con ese código.' })
                                }
                            } catch (err) {
                                setFeedback({ type: 'error', text: err.message })
                            } finally {
                                setBusyAction(null)
                            }
                        }}
                        className="w-full max-w-md rounded-xl bg-white p-5 shadow-xl dark:bg-neutral-900"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <h2 className="text-base font-bold text-slate-900 dark:text-white">📷 Captura rápida móvil</h2>
                            <button type="button" onClick={() => setMobileScanOpen(false)} className={secondaryButton}>Cerrar</button>
                        </div>
                        <p className="mt-1 text-xs text-slate-500">
                            Escanea o escribe el código de barras, SKU o MFG Part #. No genera movimientos de inventario.
                        </p>
                        <input
                            type="text"
                            autoFocus
                            value={mobileScanCode}
                            onChange={(e) => setMobileScanCode(e.target.value)}
                            placeholder="Ej. PH5536"
                            className={`${field} mt-3 w-full font-mono`}
                        />
                        <div className="mt-4 flex justify-end gap-2">
                            <button type="button" onClick={() => setMobileScanOpen(false)} className={secondaryButton}>Cancelar</button>
                            <button type="submit" disabled={busyAction !== null || !mobileScanCode.trim()} className={button}>Abrir cámara</button>
                        </div>
                    </form>
                </div>
            )}
            <MeliOrdersPanel branch={branch} flags={flags} />
        </Layout>
    )
}
