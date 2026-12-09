import { Head, Link, useForm, usePage } from '@inertiajs/react'
import Layout, { baseUrl, button, card, field, secondaryButton } from '../Layout'

function formatMxn(value) {
    if (value === null || value === undefined || value === '') return 'Sin precio autorizado'
    const num = Number(value)
    if (Number.isNaN(num)) return 'Sin precio autorizado'
    return num.toLocaleString('es-MX', { style: 'currency', currency: 'MXN' })
}

export default function Edit({
    branch,
    part,
    stock = { physical: 0, reserved: 0, available: 0 },
    pricing = {},
    draft = {},
    sourceHeaders = [],
    sourceCells = [],
    accounts = [],
    selectedAccountId = null,
    canEdit = false,
    capabilities = [],
    backUrl,
}) {
    const { flash = {} } = usePage().props

    const { data, setData, put, processing, errors } = useForm({
        meli_account_id: selectedAccountId ?? '',
        commercial_title: draft.commercial_title || '',
        commercial_brand: draft.commercial_brand || '',
        commercial_mpn: draft.commercial_mpn || '',
        commercial_description: draft.commercial_description || '',
        universal_code: draft.universal_code || '',
        meli_category_id: draft.meli_category_id || '',
        meli_category_name: draft.meli_category_name || '',
        meli_category_path: draft.meli_category_path || '',
        commercial_status: draft.commercial_status || 'draft',
    })

    const handleSubmit = (e) => {
        e.preventDefault()
        if (!canEdit) return
        put(`${baseUrl(branch)}/mercado-libre/${part.id}`)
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
                            {part.source_file_name ? ` · Origen Excel: ${part.source_file_name} (fila #${part.source_row_number})` : ''}
                        </p>
                    </div>
                </div>

                {flash?.success && (
                    <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                        {flash.success}
                    </div>
                )}

                {!canEdit && (
                    <div className="rounded-xl border border-slate-200 bg-slate-50 px-4 py-3 text-xs text-slate-700 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-300">
                        Modo solo lectura: cuentas con permiso de consulta (<code>automotive.meli.view</code>), pero no de edición (<code>automotive.meli.edit</code>).
                    </div>
                )}

                {/* Resumen operativo de stock y precio (solo lectura) */}
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <div className={card}>
                        <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Inventario físico real ({branch?.code})</h2>
                        <p className="mt-0.5 text-xs text-slate-500 dark:text-neutral-400">
                            Consultado desde <code>AutomotiveStockService</code>. No utiliza la columna Qty del Excel.
                        </p>
                        <div className="mt-3 grid grid-cols-3 gap-3 text-center">
                            <div className="rounded-lg bg-slate-50 p-2.5 dark:bg-neutral-800">
                                <div className="text-[11px] text-slate-500">Físico</div>
                                <div className="text-lg font-bold text-slate-900 dark:text-white">{stock.physical}</div>
                            </div>
                            <div className="rounded-lg bg-slate-50 p-2.5 dark:bg-neutral-800">
                                <div className="text-[11px] text-slate-500">Reservado</div>
                                <div className="text-lg font-bold text-amber-700 dark:text-amber-300">{stock.reserved}</div>
                            </div>
                            <div className="rounded-lg bg-slate-50 p-2.5 dark:bg-neutral-800">
                                <div className="text-[11px] text-slate-500">Disponible</div>
                                <div className="text-lg font-bold text-emerald-700 dark:text-emerald-300">{stock.available}</div>
                            </div>
                        </div>
                    </div>

                    <div className={card}>
                        <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Precio comercial de sucursal</h2>
                        <p className="mt-0.5 text-xs text-slate-500 dark:text-neutral-400">
                            Gestionado en el módulo Precios MXN de Autopartes. No modifica FormulaEngine ni price_rules.
                        </p>
                        <div className="mt-3 flex items-baseline justify-between">
                            <div className="text-xl font-bold text-slate-900 dark:text-white">
                                {formatMxn(pricing.sale_price_mxn)}
                            </div>
                            <span className="rounded bg-slate-100 px-2 py-0.5 text-xs font-medium text-slate-700 dark:bg-neutral-800 dark:text-neutral-300">
                                {pricing.price_status || 'unpriced'}
                            </span>
                        </div>
                        {Array.isArray(pricing.reasons) && pricing.reasons.length > 0 && (
                            <ul className="mt-2 list-disc pl-4 text-xs text-amber-700 dark:text-amber-300">
                                {pricing.reasons.map((reason, idx) => (
                                    <li key={idx}>{reason}</li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>

                {/* Formulario editable de información comercial */}
                <form onSubmit={handleSubmit} className={`${card} space-y-4`}>
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Información comercial para Mercado Libre</h2>
                            <p className="text-xs text-slate-500 dark:text-neutral-400">
                                Se guarda en <code>automotive_meli_drafts</code> sin modificar las 21 columnas del Excel original.
                            </p>
                        </div>
                        <span className="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-neutral-800 dark:text-neutral-300">
                            Publicación: {draft.publish_status || 'not_published'}
                        </span>
                    </div>

                    <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
                        <div className="md:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">
                                Título comercial ({data.commercial_title.length}/120 · recomendado ML ≤ 60)
                            </label>
                            <input
                                type="text"
                                maxLength={120}
                                disabled={!canEdit}
                                value={data.commercial_title}
                                onChange={(e) => setData('commercial_title', e.target.value)}
                                placeholder="Ej. Filtro de Aceite PH5536"
                                className={`${field} w-full`}
                            />
                            {errors.commercial_title && <p className="mt-1 text-xs text-red-600">{errors.commercial_title}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Marca comercial</label>
                            <input
                                type="text"
                                maxLength={120}
                                disabled={!canEdit}
                                value={data.commercial_brand}
                                onChange={(e) => setData('commercial_brand', e.target.value)}
                                className={`${field} w-full`}
                            />
                            {errors.commercial_brand && <p className="mt-1 text-xs text-red-600">{errors.commercial_brand}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">MFG Part Number</label>
                            <input
                                type="text"
                                maxLength={120}
                                disabled={!canEdit}
                                value={data.commercial_mpn}
                                onChange={(e) => setData('commercial_mpn', e.target.value)}
                                className={`${field} w-full`}
                            />
                            {errors.commercial_mpn && <p className="mt-1 text-xs text-red-600">{errors.commercial_mpn}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Código universal (GTIN / UPC / EAN)</label>
                            <input
                                type="text"
                                maxLength={64}
                                disabled={!canEdit}
                                value={data.universal_code}
                                onChange={(e) => setData('universal_code', e.target.value)}
                                placeholder="Solo capturar código verificado"
                                className={`${field} w-full`}
                            />
                            {errors.universal_code && <p className="mt-1 text-xs text-red-600">{errors.universal_code}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Estado comercial</label>
                            <select
                                disabled={!canEdit}
                                value={data.commercial_status}
                                onChange={(e) => setData('commercial_status', e.target.value)}
                                className={`${field} w-full`}
                            >
                                <option value="draft">Borrador</option>
                                <option value="in_review">En revisión</option>
                                <option value="ready">Listo para publicar</option>
                                <option value="blocked">Bloqueado</option>
                            </select>
                            {errors.commercial_status && <p className="mt-1 text-xs text-red-600">{errors.commercial_status}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">ID Categoría Mercado Libre</label>
                            <input
                                type="text"
                                maxLength={32}
                                disabled={!canEdit}
                                value={data.meli_category_id}
                                onChange={(e) => setData('meli_category_id', e.target.value)}
                                placeholder="Ej. MLM..."
                                className={`${field} w-full font-mono`}
                            />
                            {errors.meli_category_id && <p className="mt-1 text-xs text-red-600">{errors.meli_category_id}</p>}
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Nombre de categoría ML</label>
                            <input
                                type="text"
                                maxLength={160}
                                disabled={!canEdit}
                                value={data.meli_category_name}
                                onChange={(e) => setData('meli_category_name', e.target.value)}
                                placeholder="Ej. Filtros de Aceite"
                                className={`${field} w-full`}
                            />
                            {errors.meli_category_name && <p className="mt-1 text-xs text-red-600">{errors.meli_category_name}</p>}
                        </div>

                        <div className="md:col-span-2">
                            <label className="mb-1 block text-xs font-medium text-slate-700 dark:text-neutral-300">Descripción comercial</label>
                            <textarea
                                rows={5}
                                disabled={!canEdit}
                                value={data.commercial_description}
                                onChange={(e) => setData('commercial_description', e.target.value)}
                                placeholder="Descripción técnica verificada para Mercado Libre..."
                                className={`${field} w-full`}
                            />
                            {errors.commercial_description && <p className="mt-1 text-xs text-red-600">{errors.commercial_description}</p>}
                        </div>
                    </div>

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 pt-4 dark:border-neutral-700">
                        <Link href={backUrl} className={secondaryButton}>
                            Cancelar
                        </Link>
                        {canEdit && (
                            <button type="submit" disabled={processing} className={button}>
                                {processing ? 'Guardando...' : 'Guardar información comercial'}
                            </button>
                        )}
                    </div>
                </form>

                {/* Acciones de fases futuras claramente deshabilitadas */}
                <div className={card}>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Acciones asistidas y publicación (fases futuras)</h2>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-neutral-400">
                        Estas herramientas permanecen deshabilitadas en Fase 1 para evitar llamadas externas, consumo de cuotas o publicaciones reales.
                    </p>
                    <div className="mt-3 flex flex-wrap gap-2">
                        {[
                            'Preparar con IA · Groq GPT-OSS (Fase 2)',
                            'Categorizar con predictor ML (Fase 2)',
                            'Buscar imágenes · Catálogo ML (Fase 2)',
                            'Tomar fotografías desde celular (Fase 2)',
                            'Pegar imágenes desde portapapeles (Fase 2)',
                            'Exportar a ChatGPT Plus (Fase 2)',
                            'Importar resultados de ChatGPT (Fase 2)',
                            'Vista previa de publicación (Fase 3)',
                            'Publicar individualmente (Fase 3)',
                        ].map((label) => (
                            <button
                                key={label}
                                type="button"
                                disabled
                                className="cursor-not-allowed rounded-lg border border-slate-200 bg-slate-50 px-3 py-1.5 text-xs font-medium text-slate-400 dark:border-neutral-700 dark:bg-neutral-800 dark:text-neutral-500"
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Referencia inmutable de las 21 columnas del Excel original */}
                <div className={card}>
                    <h2 className="text-sm font-semibold text-slate-900 dark:text-white">Referencia inmutable del Excel original (21 columnas)</h2>
                    <p className="mt-0.5 text-xs text-slate-500 dark:text-neutral-400">
                        Solo lectura. Ninguna edición comercial modifica estos datos documentales.
                    </p>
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
