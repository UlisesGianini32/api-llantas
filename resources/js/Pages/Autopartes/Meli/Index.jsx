import { useMemo, useState } from 'react'
import { Head, Link, router, usePage } from '@inertiajs/react'
import Layout, { Pagination, baseUrl, card, field, secondaryButton } from '../Layout'

function formatMxn(value) {
    if (value === null || value === undefined || value === '') return 'Sin precio'
    const num = Number(value)
    if (Number.isNaN(num)) return 'Sin precio'
    return num.toLocaleString('es-MX', { style: 'currency', currency: 'MXN' })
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

function CommercialBadge({ status }) {
    const map = {
        draft: { label: 'Borrador', cls: 'bg-slate-100 text-slate-700 dark:bg-neutral-800 dark:text-neutral-300' },
        in_review: { label: 'En revisión', cls: 'bg-amber-100 text-amber-900 dark:bg-amber-950 dark:text-amber-200' },
        ready: { label: 'Listo', cls: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200' },
        blocked: { label: 'Bloqueado', cls: 'bg-red-100 text-red-900 dark:bg-red-950 dark:text-red-200' },
    }
    const item = map[status] || map.draft
    return <span className={`inline-block rounded px-2 py-0.5 text-xs font-medium ${item.cls}`}>{item.label}</span>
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
    filters = {},
    accounts = [],
    selectedAccountId = null,
    flags = {},
    canEdit = false,
    capabilities = [],
}) {
    const { flash = {} } = usePage().props
    const [searchText, setSearchText] = useState(filters.q || '')
    const [selectedIds, setSelectedIds] = useState([])

    const rows = products?.data || []
    const pageIds = useMemo(() => rows.map((r) => r.id), [rows])
    const allPageSelected = pageIds.length > 0 && pageIds.every((id) => selectedIds.includes(id))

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

    return (
        <Layout branch={branch} capabilities={capabilities} title="Mercado Libre">
            <Head title={`Mercado Libre · Autopartes ${branch?.name || ''}`} />

            <div className="space-y-5">
                {/* Encabezado y estado de fase */}
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2">
                            <h1 className="text-xl font-bold text-slate-900 dark:text-white">
                                Autopartes Mercado Libre · {branch?.name}
                            </h1>
                            <span className="rounded-full bg-indigo-100 px-2.5 py-0.5 text-xs font-semibold text-indigo-800 dark:bg-indigo-950 dark:text-indigo-200">
                                Fase 1 · Panel comercial
                            </span>
                        </div>
                        <p className="mt-1 text-sm text-slate-600 dark:text-neutral-400">
                            Preparación comercial aislada del catálogo de autopartes. El stock se consulta en tiempo real desde inventario físico (no desde Qty del Excel).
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

                {/* Aviso de alcance Fase 1 */}
                <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/40 dark:text-amber-200">
                    <strong>Modo preparación (Fase 1):</strong> Puedes consultar indicadores, filtrar productos, seleccionar lotes y editar fichas comerciales locales sin alterar el Excel original.
                    Las acciones de <strong>IA (Groq GPT-OSS)</strong>, <strong>ChatGPT Plus</strong>, <strong>fotografías</strong> y <strong>publicación en Mercado Libre</strong> permanecen deshabilitadas hasta sus fases autorizadas.
                </div>

                {flash?.success && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                        {flash.success}
                    </div>
                )}

                {/* Indicadores comerciales (KPIs) */}
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-4 lg:grid-cols-8">
                    <div className="rounded-xl border border-slate-200 bg-white p-3 dark:border-neutral-700 dark:bg-neutral-900">
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Con stock disp.</div>
                        <div className="mt-1 text-lg font-bold text-slate-900 dark:text-white">{summary.with_available_stock ?? 0}</div>
                        <div className="text-[11px] text-slate-400">de {summary.total_catalog ?? 0}</div>
                    </div>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'categorized', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-indigo-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Categorizados</div>
                        <div className="mt-1 text-lg font-bold text-indigo-700 dark:text-indigo-300">{summary.categorized ?? 0}</div>
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'pending_category', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-amber-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Pend. categorizar</div>
                        <div className="mt-1 text-lg font-bold text-amber-700 dark:text-amber-300">{summary.pending_category ?? 0}</div>
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'pending_media', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-amber-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Pend. fotos</div>
                        <div className="mt-1 text-lg font-bold text-amber-700 dark:text-amber-300">{summary.pending_media ?? 0}</div>
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'pending_price', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-amber-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Pend. precio</div>
                        <div className="mt-1 text-lg font-bold text-amber-700 dark:text-amber-300">{summary.pending_price ?? 0}</div>
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'ready', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-emerald-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Listos</div>
                        <div className="mt-1 text-lg font-bold text-emerald-700 dark:text-emerald-300">{summary.ready ?? 0}</div>
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'published', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-emerald-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Publicados</div>
                        <div className="mt-1 text-lg font-bold text-emerald-700 dark:text-emerald-300">{summary.published ?? 0}</div>
                    </button>
                    <button
                        type="button"
                        onClick={() => navigate({ status_filter: 'error', page: 1 })}
                        className="rounded-xl border border-slate-200 bg-white p-3 text-left transition hover:border-red-400 dark:border-neutral-700 dark:bg-neutral-900"
                    >
                        <div className="text-[11px] font-medium text-slate-500 dark:text-neutral-400">Errores</div>
                        <div className="mt-1 text-lg font-bold text-red-700 dark:text-red-300">{summary.error ?? 0}</div>
                    </button>
                </div>

                {/* Barra de filtros y búsqueda estilo SYSCOM */}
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
                            <button type="submit" className={secondaryButton}>
                                Buscar
                            </button>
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

                    {/* Barra de acciones masivas (Fase 2 / Fase 3 claramente deshabilitadas) */}
                    <div className="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-dashed border-slate-300 bg-slate-50 px-3 py-2 text-xs dark:border-neutral-700 dark:bg-neutral-800/50">
                        <div className="flex items-center gap-2 text-slate-700 dark:text-neutral-300">
                            <span className="font-semibold">
                                {selectedIds.length} seleccionado(s)
                            </span>
                            {selectedIds.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() => setSelectedIds([])}
                                    className="text-indigo-600 hover:underline dark:text-indigo-400"
                                >
                                    Limpiar selección
                                </button>
                            )}
                        </div>

                        <div className="flex flex-wrap items-center gap-1.5">
                            <button
                                type="button"
                                disabled
                                title="Disponible en Fase 2 (Groq GPT-OSS-120B / 20B)"
                                className="cursor-not-allowed rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-500"
                            >
                                Preparar con IA (Fase 2)
                            </button>
                            <button
                                type="button"
                                disabled
                                title="Disponible en Fase 2 (Predictor de categorías ML)"
                                className="cursor-not-allowed rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-500"
                            >
                                Categorizar (Fase 2)
                            </button>
                            <button
                                type="button"
                                disabled
                                title="Disponible en Fase 2 (Puente semiautomático ChatGPT Plus)"
                                className="cursor-not-allowed rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-500"
                            >
                                Exportar a ChatGPT (Fase 2)
                            </button>
                            <button
                                type="button"
                                disabled
                                title="Disponible en Fase 2 (Importación validada ChatGPT Plus)"
                                className="cursor-not-allowed rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-500"
                            >
                                Importar de ChatGPT (Fase 2)
                            </button>
                            <button
                                type="button"
                                disabled
                                title="Disponible en Fase 3 (Publicación masiva controlada)"
                                className="cursor-not-allowed rounded-md border border-slate-300 bg-white px-2.5 py-1 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-900 dark:text-neutral-500"
                            >
                                Publicar seleccionados (Fase 3)
                            </button>
                        </div>
                    </div>
                </div>

                {/* Tabla comercial (16 columnas requeridas) */}
                <div className="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm dark:border-neutral-700 dark:bg-neutral-900">
                    <div className="overflow-x-auto">
                        <table className="min-w-full divide-y divide-slate-200 text-left text-xs dark:divide-neutral-800">
                            <thead className="bg-slate-50 text-[11px] font-semibold uppercase tracking-wide text-slate-600 dark:bg-neutral-800/80 dark:text-neutral-300">
                                <tr>
                                    <th className="px-3 py-2.5">
                                        <input
                                            type="checkbox"
                                            aria-label="Seleccionar página"
                                            checked={allPageSelected}
                                            onChange={toggleSelectAll}
                                            className="rounded border-slate-300 text-indigo-600"
                                        />
                                    </th>
                                    <th className="px-3 py-2.5">Fotografía</th>
                                    <th className="px-3 py-2.5">SKU</th>
                                    <th className="px-3 py-2.5">MFG Part #</th>
                                    <th className="px-3 py-2.5">Marca</th>
                                    <th className="px-3 py-2.5">Descripción original</th>
                                    <th className="px-3 py-2.5">Título comercial</th>
                                    <th className="px-3 py-2.5">Categoría ML</th>
                                    <th className="px-3 py-2.5 text-right">Físico</th>
                                    <th className="px-3 py-2.5 text-right">Reserv.</th>
                                    <th className="px-3 py-2.5 text-right">Disp.</th>
                                    <th className="px-3 py-2.5 text-right">Precio venta</th>
                                    <th className="px-3 py-2.5">Comercial</th>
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
                                                <input
                                                    type="checkbox"
                                                    aria-label={`Seleccionar ${row.code}`}
                                                    checked={selectedIds.includes(row.id)}
                                                    onChange={() => toggleSelectRow(row.id)}
                                                    className="rounded border-slate-300 text-indigo-600"
                                                />
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                {row.primary_image_url ? (
                                                    <img
                                                        src={row.primary_image_url}
                                                        alt={row.commercial_title || row.code}
                                                        className="h-10 w-10 rounded border border-slate-200 object-contain bg-white"
                                                    />
                                                ) : (
                                                    <div className="flex h-10 w-10 items-center justify-center rounded border border-dashed border-slate-300 bg-slate-50 text-[10px] text-slate-400 dark:border-neutral-700 dark:bg-neutral-800">
                                                        Sin foto
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top font-mono">
                                                <div className="font-semibold text-slate-900 dark:text-white">{row.code}</div>
                                                {row.item_number && row.item_number !== row.code && (
                                                    <div className="text-[11px] text-slate-500">Item: {row.item_number}</div>
                                                )}
                                                {row.is_pilot && (
                                                    <span className="mt-0.5 inline-block rounded bg-indigo-100 px-1.5 py-0.5 text-[10px] font-semibold text-indigo-800 dark:bg-indigo-950 dark:text-indigo-200">
                                                        Piloto
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top font-mono text-slate-700 dark:text-neutral-300">
                                                {row.mpn || '—'}
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-slate-700 dark:text-neutral-300">
                                                {row.brand || '—'}
                                            </td>
                                            <td className="max-w-[200px] px-3 py-2.5 align-top text-slate-600 dark:text-neutral-400">
                                                <div className="line-clamp-2" title={row.original_description || ''}>
                                                    {row.original_description || '—'}
                                                </div>
                                            </td>
                                            <td className="max-w-[220px] px-3 py-2.5 align-top">
                                                {row.commercial_title ? (
                                                    <div className="line-clamp-2 font-medium text-slate-900 dark:text-white" title={row.commercial_title}>
                                                        {row.commercial_title}
                                                    </div>
                                                ) : (
                                                    <span className="italic text-slate-400">Sin título comercial</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                {row.meli_category_id ? (
                                                    <div>
                                                        <div className="font-mono font-medium text-indigo-700 dark:text-indigo-300">{row.meli_category_id}</div>
                                                        {row.meli_category_name && (
                                                            <div className="max-w-[140px] truncate text-[11px] text-slate-500" title={row.meli_category_name}>
                                                                {row.meli_category_name}
                                                            </div>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <span className="text-amber-700 dark:text-amber-300">Pendiente</span>
                                                )}
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-right font-mono text-slate-700 dark:text-neutral-300">
                                                {row.physical_stock}
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-right font-mono text-slate-500 dark:text-neutral-400">
                                                {row.reserved_stock}
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-right font-mono font-bold text-slate-900 dark:text-white">
                                                <span className={row.available_stock > 0 ? 'text-emerald-700 dark:text-emerald-300' : 'text-slate-400'}>
                                                    {row.available_stock}
                                                </span>
                                            </td>
                                            <td className="px-3 py-2.5 align-top text-right whitespace-nowrap">
                                                <div className="font-semibold text-slate-900 dark:text-white">{formatMxn(row.sale_price_mxn)}</div>
                                                <PriceStatusBadge status={row.price_status} />
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                <CommercialBadge status={row.commercial_status} />
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                <MediaBadge status={row.media_status} count={row.media_count} />
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                <PublishBadge status={row.publish_status} mlmId={row.mlm_id} lastError={row.last_error} />
                                            </td>
                                            <td className="px-3 py-2.5 align-top">
                                                <div className="flex flex-wrap items-center gap-1">
                                                    <Link
                                                        href={row.edit_url}
                                                        className="rounded bg-indigo-600 px-2 py-1 text-[11px] font-semibold text-white hover:bg-indigo-700"
                                                    >
                                                        {canEdit ? 'Editar' : 'Ver ficha'}
                                                    </Link>
                                                    <button
                                                        type="button"
                                                        disabled
                                                        title="Preparar con IA · disponible en Fase 2"
                                                        className="cursor-not-allowed rounded border border-slate-200 px-1.5 py-1 text-[10px] text-slate-400 dark:border-neutral-700"
                                                    >
                                                        IA
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled
                                                        title="Buscar / tomar / pegar fotografías · disponible en Fase 2"
                                                        className="cursor-not-allowed rounded border border-slate-200 px-1.5 py-1 text-[10px] text-slate-400 dark:border-neutral-700"
                                                    >
                                                        Fotos
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled
                                                        title="Vista previa · disponible en Fase 3"
                                                        className="cursor-not-allowed rounded border border-slate-200 px-1.5 py-1 text-[10px] text-slate-400 dark:border-neutral-700"
                                                    >
                                                        Vista previa
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled
                                                        title="Publicar en Mercado Libre · disponible en Fase 3"
                                                        className="cursor-not-allowed rounded border border-slate-200 px-1.5 py-1 text-[10px] text-slate-400 dark:border-neutral-700"
                                                    >
                                                        Publicar
                                                    </button>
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
        </Layout>
    )
}
