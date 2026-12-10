<?php

use App\Http\Controllers\Autopartes\CatalogController;
use App\Http\Controllers\Autopartes\DiscountController;
use App\Http\Controllers\Autopartes\ImportController;
use App\Http\Controllers\Autopartes\InventoryController;
use App\Http\Controllers\Autopartes\MeliAiController;
use App\Http\Controllers\Autopartes\MeliController;
use App\Http\Controllers\Autopartes\MeliMediaController;
use App\Http\Controllers\Autopartes\MeliOrderOperationsController;
use App\Http\Controllers\Autopartes\MeliPublishController;
use App\Http\Controllers\Autopartes\MovementController;
use App\Http\Controllers\Autopartes\PosController;
use App\Http\Controllers\Autopartes\PriceController;
use App\Http\Controllers\Autopartes\ReceiptController;
use App\Http\Controllers\Autopartes\ReportController;
use App\Http\Controllers\Autopartes\SaleHistoryController;
use App\Http\Controllers\Autopartes\SellerController;
use App\Http\Middleware\RequireAutopartesEnabled;
use Illuminate\Support\Facades\Route;

// Explicit capability checks in every controller action; no inherited role grants.
Route::middleware(['auth', RequireAutopartesEnabled::class])->prefix('autopartes/{branch:code}')->name('autopartes.')->group(function (): void {
    Route::get('/', [CatalogController::class, 'index'])->name('index');
    Route::get('/registros/{row}', [CatalogController::class, 'show'])->name('show');

    // Inventario físico de sucursal y verificación de identidad
    Route::get('/inventario', [InventoryController::class, 'index'])->name('inventory.index');
    Route::post('/identidades/{part}/verificar', [InventoryController::class, 'resolveIdentity'])->name('identities.resolve');

    // Recepción y entradas mediante código de barras
    Route::get('/entradas', [ReceiptController::class, 'index'])->name('receipts.index');
    Route::post('/entradas', [ReceiptController::class, 'store'])->name('receipts.store');
    Route::post('/entradas/buscar-codigo', [ReceiptController::class, 'lookup'])->name('receipts.lookup');
    Route::get('/entradas/{receipt}', [ReceiptController::class, 'show'])->name('receipts.show');
    Route::post('/entradas/{receipt}/partidas', [ReceiptController::class, 'addItem'])->name('receipts.items.store');
    Route::patch('/entradas/{receipt}/partidas/{item}', [ReceiptController::class, 'updateItem'])->name('receipts.items.update');
    Route::delete('/entradas/{receipt}/partidas/{item}', [ReceiptController::class, 'removeItem'])->name('receipts.items.destroy');
    Route::post('/entradas/{receipt}/confirmar', [ReceiptController::class, 'confirm'])->name('receipts.confirm');

    // Historial de movimientos y ajustes auditados de stock
    Route::get('/movimientos', [MovementController::class, 'index'])->name('movements.index');
    Route::post('/ajustes', [MovementController::class, 'storeAdjustment'])->name('adjustments.store');
    Route::post('/ajustes/{adjustment}/aprobar', [MovementController::class, 'approveAdjustment'])->name('adjustments.approve');

    // Importaciones de catálogo Excel
    Route::get('/importaciones', [ImportController::class, 'index'])->name('imports.index');
    Route::post('/importaciones', [ImportController::class, 'store'])->middleware('throttle:6,1')->name('imports.store');
    Route::get('/importaciones/{run}', [ImportController::class, 'show'])->name('imports.show');
    Route::post('/importaciones/{run}/confirmar', [ImportController::class, 'confirm'])->name('imports.confirm');
    Route::post('/importaciones/{run}/reintentar', [ImportController::class, 'retry'])->name('imports.retry');
    Route::get('/importaciones/{run}/original', [ImportController::class, 'download'])->name('imports.original');

    // Fase 4: Punto de venta exclusivo de Autopartes Hermosillo
    Route::get('/pos', [PosController::class, 'index'])->name('pos.index');
    Route::get('/pos/productos', [PosController::class, 'searchProducts'])->name('pos.products.search');
    Route::post('/pos/escanear', [PosController::class, 'lookupCode'])->name('pos.lookup');
    Route::post('/pos/calcular', [PosController::class, 'calculateCart'])->name('pos.calculate');
    Route::post('/pos/descuento-manual/solicitar', [PosController::class, 'requestDiscountApproval'])->name('pos.discounts.request');
    Route::post('/pos/descuento-manual/{approval}/aprobar', [PosController::class, 'approveDiscountRequest'])->name('pos.discounts.approve');
    Route::post('/pos/ventas', [PosController::class, 'storeSale'])->name('pos.sales.store');
    Route::get('/pos/ventas/{sale}/ticket', [PosController::class, 'receipt'])->name('pos.sales.receipt');
    Route::post('/pos/ventas/{sale}/reimprimir', [PosController::class, 'reprintReceipt'])->name('pos.sales.reprint');
    Route::post('/pos/cajas', [PosController::class, 'storeRegister'])->name('pos.registers.store');
    Route::post('/pos/turnos/abrir', [PosController::class, 'openShift'])->name('pos.shifts.open');
    Route::post('/pos/turnos/{shift}/movimientos', [PosController::class, 'addCashMovement'])->name('pos.shifts.movements.store');
    Route::post('/pos/turnos/{shift}/cerrar', [PosController::class, 'closeShift'])->name('pos.shifts.close');

    // Administración de vendedores
    Route::get('/vendedores', [SellerController::class, 'index'])->name('sellers.index');
    Route::post('/vendedores', [SellerController::class, 'store'])->name('sellers.store');
    Route::patch('/vendedores/{seller}', [SellerController::class, 'update'])->name('sellers.update');

    // Administración de precios en MXN y disponibilidad comercial local
    Route::get('/precios', [PriceController::class, 'index'])->name('prices.index');
    Route::post('/precios/lote/vista-previa', [PriceController::class, 'previewBatch'])->name('prices.batch.preview');
    Route::post('/precios/lote/aplicar', [PriceController::class, 'applyBatch'])->name('prices.batch.apply');
    Route::post('/precios/importar/vista-previa', [PriceController::class, 'previewImport'])->name('prices.import.preview');
    Route::post('/precios/importar/confirmar', [PriceController::class, 'applyImport'])->name('prices.import.apply');
    Route::post('/precios/{part}', [PriceController::class, 'update'])->name('prices.update');
    Route::get('/precios/{part}/historial', [PriceController::class, 'history'])->name('prices.history');

    // Administración de reglas de descuento por mayoreo y política comercial
    Route::get('/descuentos', [DiscountController::class, 'index'])->name('discounts.index');
    Route::patch('/descuentos/politica-comercial', [DiscountController::class, 'updatePolicy'])->name('discounts.policy.update');
    Route::post('/descuentos', [DiscountController::class, 'store'])->name('discounts.store');
    Route::patch('/descuentos/{rule}', [DiscountController::class, 'update'])->name('discounts.update');

    // Historial de ventas, cancelaciones y devoluciones
    Route::get('/ventas', [SaleHistoryController::class, 'index'])->name('sales.index');
    Route::post('/ventas/{sale}/cancelar', [SaleHistoryController::class, 'cancel'])->name('sales.cancel');
    Route::post('/ventas/{sale}/devolver', [SaleHistoryController::class, 'returnItems'])->name('sales.return');

    // Reportes por vendedor y exportación CSV autorizada
    Route::get('/reportes', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reportes/exportar', [ReportController::class, 'exportCsv'])->name('reports.export');

    // Fase 1 + Fase 2: Panel comercial y motor IA gratuito de Autopartes Mercado Libre (feature-flagged, aislado)
    Route::get('/mercado-libre', [MeliController::class, 'index'])->name('meli.index');
    Route::get('/mercado-libre/{part}/editar', [MeliController::class, 'edit'])->name('meli.edit');
    Route::put('/mercado-libre/{part}', [MeliController::class, 'update'])->name('meli.update');
    Route::post('/mercado-libre/ia/preparar', [MeliAiController::class, 'enrichBatch'])->name('meli.ai.enrich');
    Route::post('/mercado-libre/categorias/predecir', [MeliAiController::class, 'categorizeBatch'])->name('meli.categories.predict');
    Route::post('/mercado-libre/chatgpt/exportar', [MeliAiController::class, 'exportChatGpt'])->name('meli.chatgpt.export');
    Route::post('/mercado-libre/chatgpt/importar', [MeliAiController::class, 'importChatGpt'])->name('meli.chatgpt.import');
    Route::post('/mercado-libre/{part}/propuestas/{proposal}/revisar', [MeliAiController::class, 'reviewProposal'])->name('meli.proposals.review');
    Route::post('/mercado-libre/{part}/propuestas/{proposal}/refrescar', [MeliAiController::class, 'refreshProposalDiff'])->name('meli.proposals.refresh');
    Route::post('/mercado-libre/{part}/contradicciones/resolver', [MeliAiController::class, 'resolveContradiction'])->name('meli.contradictions.resolve');
    Route::post('/mercado-libre/{part}/aprobar', [MeliAiController::class, 'approveDraft'])->name('meli.approve');

    // Fase 3: Motor inteligente de fotografías ($0 USD, sin almacenamiento permanente en Plesk)
    Route::post('/mercado-libre/fotos/buscar', [MeliMediaController::class, 'searchBatch'])->name('meli.media.search');
    Route::post('/mercado-libre/fotos/importar-fabricantes', [MeliMediaController::class, 'importManufacturerCsv'])->name('meli.media.import_manufacturers');
    Route::post('/mercado-libre/fotos/buscar-codigo', [MeliMediaController::class, 'lookupMobilePart'])->name('meli.media.lookup');
    Route::post('/mercado-libre/{part}/fotos/url', [MeliMediaController::class, 'registerUrl'])->name('meli.media.register_url');
    Route::post('/mercado-libre/{part}/fotos/cargar', [MeliMediaController::class, 'uploadToMeli'])->name('meli.media.upload');
    Route::post('/mercado-libre/{part}/fotos/reordenar', [MeliMediaController::class, 'reorder'])->name('meli.media.reorder');
    Route::post('/mercado-libre/{part}/fotos/{candidate}/aprobar', [MeliMediaController::class, 'approve'])->name('meli.media.approve');
    Route::post('/mercado-libre/{part}/fotos/{candidate}/rechazar', [MeliMediaController::class, 'reject'])->name('meli.media.reject');
    Route::post('/mercado-libre/{part}/fotos/{candidate}/principal', [MeliMediaController::class, 'setPrimary'])->name('meli.media.primary');
    Route::delete('/mercado-libre/{part}/fotos/{candidate}', [MeliMediaController::class, 'destroy'])->name('meli.media.destroy');

    // Fase 4: Publicador exclusivo, cupos HMO, pausa, reconciliación y sincronización de stock
    Route::post('/mercado-libre/{part}/precio-canal/aprobar', [MeliPublishController::class, 'approveChannelPrice'])->name('meli.channel_price.approve');
    Route::post('/mercado-libre/{part}/cupo', [MeliPublishController::class, 'allocateQuota'])->name('meli.quota.allocate');
    Route::post('/mercado-libre/{part}/vista-previa', [MeliPublishController::class, 'preview'])->name('meli.publish.preview');
    Route::post('/mercado-libre/{part}/publicar', [MeliPublishController::class, 'publishSingle'])->name('meli.publish.single');
    Route::post('/mercado-libre/publicar-lote', [MeliPublishController::class, 'publishBatch'])->name('meli.publish.batch');
    Route::post('/mercado-libre/publicaciones/{publication}/pausar', [MeliPublishController::class, 'pause'])->name('meli.publications.pause');
    Route::post('/mercado-libre/publicaciones/{publication}/reconciliar', [MeliPublishController::class, 'reconcile'])->name('meli.publications.reconcile');
    Route::post('/mercado-libre/stock/sincronizar', [MeliPublishController::class, 'syncStock'])->name('meli.stock.sync');

    // Fase 5.1: Operación real de pedidos HMO (despacho físico, devoluciones idempotentes y recuperación)
    Route::get('/mercado-libre/pedidos', [MeliOrderOperationsController::class, 'index'])->name('meli.orders.index');
    Route::post('/mercado-libre/pedidos/{order}/despachar', [MeliOrderOperationsController::class, 'confirmDispatch'])->name('meli.orders.dispatch');
    Route::post('/mercado-libre/pedidos/{order}/devolucion', [MeliOrderOperationsController::class, 'confirmReturn'])->name('meli.orders.return');
    Route::post('/mercado-libre/pedidos/recuperar/{failure}', [MeliOrderOperationsController::class, 'retryFailure'])->name('meli.orders.recover');
});
