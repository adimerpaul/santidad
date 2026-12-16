<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\UserController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\CarouselController;
use App\Http\Controllers\TiendaController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\AgenciaController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\SubcategoryController;
use App\Http\Controllers\UnidController;
use App\Http\Controllers\BuyController;
use App\Http\Controllers\TransferHistoryController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\SiatController;
use App\Http\Controllers\QrPagoController;
use App\Http\Controllers\AppMovilController;
use App\Http\Controllers\DeliveryController;
use App\Http\Controllers\CashClosureController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\MessengerWebhookController;
use App\Http\Controllers\WhatsAppTestWebhookController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// --- Notificaciones (públicas si así lo quieres) ---
Route::post('/internal/whatsapp-ai/execute', [\App\Http\Controllers\WhatsAppAiInternalController::class, 'execute'])
    ->middleware([\App\Http\Middleware\AuthenticateWhatsAppAi::class, 'throttle:600,1,whatsapp-ai-internal']);

Route::get('/notificaciones/{agencia}', [NotificacionController::class, 'index']);
Route::get('/notificaciones-enviadas/{agencia}', [NotificacionController::class, 'enviadas']);
Route::put('/notificaciones/{id}/leer', [NotificacionController::class, 'marcarComoLeida']);

Route::get('distribuidoras-list', [ProductController::class, 'getDistribuidoras']);


// --- Público / pre-auth ---
Route::get('webhooks/messenger', [MessengerWebhookController::class, 'verify']);
Route::post('webhooks/messenger', [MessengerWebhookController::class, 'receive'])
    ->middleware(\App\Http\Middleware\PublishSupportChanges::class);
Route::get('webhooks/whatsapp', [WhatsAppTestWebhookController::class, 'verify']);
Route::post('webhooks/whatsapp', [WhatsAppTestWebhookController::class, 'receive']);
Route::get('support/cases/{caseId}/messages/{messageId}/media', [\App\Http\Controllers\SupportCaseController::class, 'streamMedia'])
    ->whereNumber(['caseId', 'messageId'])
    ->middleware('throttle:120,1');

Route::post('/login', [UserController::class,'login']);
Route::post('upload/{id}/{option}', [UploadController::class, 'upload']);
Route::get('/carouselsPage', [CarouselController::class,'carouselsPage']);
Route::get('/carouselsMini', [CarouselController::class,'carouselsMini']);
Route::get('/productos', [TiendaController::class,'productos']);
Route::get('/sucursales', [TiendaController::class,'sucursales']);
Route::get('/productos/{id}', [TiendaController::class,'productosId']);
Route::get('/top-sellers', [SalesController::class, 'topSellers']);
Route::get('carouselsMedio', [CarouselController::class, 'carouselsMedio']);
Route::get('carouselsAplicacion', [CarouselController::class, 'carouselsAplicacion']);

Route::post('/orders', [OrderController::class, 'store']);                  // crear pedido
Route::get('/orders/{orderNumber}', [OrderController::class, 'showByNumber']); // recuperar por número (para “ventas” luego)
Route::post('/stock/verificar-sucursal', [ProductController::class, 'verificarStockSucursal']);

// ✅ Sugerencias predictivas (antes de /products)
Route::get('/products/suggest', [ProductController::class, 'suggest'])
    ->name('products.suggest')
    ->middleware('throttle:60,1');

// === PÚBLICO (solo lectura) ===
Route::get('/categories', [CategoryController::class, 'index'])
    ->middleware('throttle:120,1');
Route::get('/categories/{category}', [CategoryController::class, 'show'])
    ->middleware('throttle:120,1');

Route::get('/subcategories', [SubcategoryController::class, 'index'])
    ->middleware('throttle:120,1');
Route::get('/subcategories/{subcategory}', [SubcategoryController::class, 'show'])
    ->middleware('throttle:120,1');

Route::get('/productsSale', [ProductController::class,'productsSale'])
    ->middleware('throttle:120,1');

Route::get('/publicidad-actual', [App\Http\Controllers\PublicidadController::class, 'publicidadActual'])
    ->middleware('throttle:120,1');

// Route::get('/publicidad-sync', [App\Http\Controllers\PublicidadSyncController::class, 'show'])->middleware('throttle:120,1');
// Route::post('/publicidad-sync/durations', [App\Http\Controllers\PublicidadSyncController::class, 'durations'])->middleware('throttle:120,1');

// --- App móvil (catálogo público, los pedidos se envían por WhatsApp) ---
Route::get('/app/config', [AppMovilController::class, 'config'])
    ->middleware('throttle:120,1');
Route::get('/app/productos', [AppMovilController::class, 'productos'])
    ->middleware('throttle:120,1');
Route::get('/app/productos/{id}', [AppMovilController::class, 'productoDetalle'])
    ->middleware('throttle:120,1');

// --- Delivery (API pública: imagen, precio, descuento y stock por sucursal) ---
Route::prefix('delivery')->middleware('throttle:120,1')->group(function () {
    Route::get('sucursales', [DeliveryController::class, 'sucursales']);
    Route::get('productos', [DeliveryController::class, 'productos']);
    Route::get('productos/{id}', [DeliveryController::class, 'producto'])->whereNumber('id');
});


// --- PROTEGIDAS ---
Route::group(['middleware' => 'auth:sanctum'], function () {

    Route::prefix('support')->controller(\App\Http\Controllers\SupportCaseController::class)->group(function () {
        Route::get('realtime-ticket', 'realtimeTicket');
        Route::get('summary', 'summary');
        Route::get('branches', 'branches');
        Route::get('cases', 'index');
        Route::post('cases', 'store');
        Route::get('cases/{id}', 'show')->whereNumber('id');
        Route::patch('cases/{id}', 'update')->whereNumber('id');
        Route::delete('cases/{id}', 'destroy')->whereNumber('id');
        Route::post('cases/{id}/messages', 'addMessage')->whereNumber('id');
        Route::post('cases/{id}/whatsapp-replies', 'sendWhatsAppReply')->whereNumber('id');
        Route::post('cases/{id}/messenger-replies', 'sendMessengerReply')->whereNumber('id');
        Route::patch('cases/{id}/branch', 'assign')->whereNumber('id');
        Route::patch('cases/{id}/tags', 'updateTags')->whereNumber('id');
    });
    Route::prefix('support/ai')->controller(\App\Http\Controllers\WhatsAppAiController::class)->middleware('throttle:20,1,support-ai')->group(function () {
        Route::get('/', 'show');
        Route::put('/', 'update');
        Route::post('connection', 'probe');
        Route::post('preview', 'preview');
        Route::delete('preview/{session}', 'resetPreview')->whereUuid('session');
        Route::post('events/{id}/recover', 'recover')->whereUuid('id');
    });
    Route::prefix('support/bot-catalog')->controller(\App\Http\Controllers\WhatsAppBotCatalogController::class)->middleware('throttle:60,1,support-bot-catalog')->group(function () {
        Route::get('overview', 'overview');
        Route::get('products', 'products');
        Route::patch('products/{id}', 'updateProduct')->whereNumber('id');
        Route::post('bulk', 'bulkUpdate');
    });

    Route::apiResource('publicidad', App\Http\Controllers\PublicidadController::class);
    Route::post('publicidad/play', [App\Http\Controllers\PublicidadController::class, 'play']);
    Route::post('publicidad/{id}/toggle',[App\Http\Controllers\PublicidadController::class, 'toggleActive']);

    Route::post('/me', [UserController::class,'me']);
    Route::post('/logout', [UserController::class,'logout']);

    Route::resource('/user', UserController::class);

    // Catálogos agrupados: una sola petición en vez de una por lista
    Route::get('/catalogos', [App\Http\Controllers\CatalogoController::class, 'index']);

    // Cash Closures
    Route::get('/cash-closures/current-status', [CashClosureController::class, 'currentStatus']);
    Route::get('/cash-closures/gaps', [CashClosureController::class, 'gaps']);
    Route::get('/cash-closures/report-options', [CashClosureController::class, 'reportOptions']);
    Route::get('/cash-closures/report', [CashClosureController::class, 'report']);
    Route::post('/cash-closures/open', [CashClosureController::class, 'open']);
    Route::post('/cash-closures/close', [CashClosureController::class, 'close']);
    Route::post('/cash-closures/{id}/confirm-pending', [CashClosureController::class, 'confirmPending']);
    Route::apiResource('/cash-closures', CashClosureController::class)->only(['index']);

    // Categories: escritura protegida (index/show ya públicos)
    Route::resource('/categories', CategoryController::class)->except(['index','show']);

    // Subcategories: escritura protegida (index/show ya públicos)
    Route::resource('/subcategories', SubcategoryController::class)->except(['index','show']);

    Route::resource('/agencias', AgenciaController::class);
    Route::get('/promotions/announcements', [PromotionController::class, 'announcements']);
    Route::apiResource('/promotions', PromotionController::class);
    Route::get('/trae', [\App\Http\Controllers\TraeController::class, 'index']);
    Route::get('/internal-combos/available', [\App\Http\Controllers\InternalComboController::class, 'available']);
    Route::post('/internal-combos/preview', [\App\Http\Controllers\InternalComboController::class, 'preview']);
    Route::post('/internal-combos/{id}/load', [\App\Http\Controllers\InternalComboController::class, 'load'])->whereNumber('id');
    Route::get('/internal-combos/{id}/substitutes', [\App\Http\Controllers\InternalComboController::class, 'substitutes'])->whereNumber('id');
    Route::get('/internal-combos', [\App\Http\Controllers\InternalComboController::class, 'index']);
    Route::post('/internal-combos', [\App\Http\Controllers\InternalComboController::class, 'store']);
    Route::put('/internal-combos/{id}', [\App\Http\Controllers\InternalComboController::class, 'update'])->whereNumber('id');
    Route::delete('/internal-combos/{id}', [\App\Http\Controllers\InternalComboController::class, 'destroy'])->whereNumber('id');
    Route::put('/trae/settings', [\App\Http\Controllers\TraeController::class, 'settings']);
    Route::get('/trae/products', [\App\Http\Controllers\TraeController::class, 'products']);
    Route::get('/trae/sales', [\App\Http\Controllers\TraeController::class, 'sales']);
    Route::post('/trae/rules', [\App\Http\Controllers\TraeController::class, 'saveRule']);
    Route::delete('/trae/rules/{id}', [\App\Http\Controllers\TraeController::class, 'destroy'])->whereNumber('id');
    Route::resource('/products', ProductController::class);
    Route::resource('/unids', UnidController::class);

    Route::get('/carousels', [CarouselController::class,'index']);
    Route::post('/carousels', [CarouselController::class,'store']);
    Route::delete('/carousels/{carousel}', [CarouselController::class,'destroy']);
    Route::put('/carousels/{id}', [CarouselController::class,'update']);
    Route::post('/carouselsFile/{id}', [CarouselController::class,'storeFile']);

    Route::get('/unidAll', [UnidController::class,'unidAll']);
    Route::get('/productsAll', [ProductController::class,'productsAll']);

    Route::post('/duplicateProduct', [ProductController::class,'duplicateProduct']);
    Route::post('/moverProducto', [ProductController::class,'moverProducto']);
    Route::post('/transferencias-multiples', [ProductController::class, 'transferenciasMultiples']);
    // OJO: /productsSale YA está público arriba, así que aquí LO QUITAMOS para no duplicar
    Route::post('/agregarSucursal', [ProductController::class,'agregarSucursal']);

    Route::resource('/clients', ClientController::class);
    Route::get('/clientsProvider', [ClientController::class,'indexProvider']);
    Route::get('/reportTotal/{fechaInicio}/{fechaFin}', [SalesController::class,'reportTotal']);
    Route::get('/reportTotalIngreso/{fechaInicio}/{fechaFin}', [SalesController::class,'reportTotalIngreso']);
    Route::get('/reportTotalEgreso/{fechaInicio}/{fechaFin}', [SalesController::class,'reportTotalEgreso']);
    Route::resource('/documents', DocumentController::class);
    Route::get('/providers', [ClientController::class,'providers']);
    Route::put('/updatePassword/{user}', [UserController::class,'updatePassword']);

    Route::get('/sale-requests/{id}', [SalesController::class, 'requestStatus'])->whereUuid('id');
    Route::resource('/sales', SalesController::class);
    Route::get('/salesAnular/{id}', [SalesController::class,'salesAnular']);
    Route::get('/salesRevertir/{id}', [SalesController::class,'salesRevertir']);
    Route::post('/salesEnviarPaquete/{id}', [SalesController::class,'salesEnviarPaquete']);

    Route::post('/qr/generar', [QrPagoController::class,'generar']);
    Route::get('/qr/estado/{qrId}', [QrPagoController::class,'estado']);
    Route::post('/qr/cancelar', [QrPagoController::class,'cancelar']);
    Route::get('/qr/pagados', [QrPagoController::class,'pagados']);
    Route::get('/qr/ventas-candidatas', [QrPagoController::class,'ventasCandidatas']);
    Route::post('/qr/vincular', [QrPagoController::class,'vincular']);
    Route::post('/qr/desvincular', [QrPagoController::class,'desvincular']);

    Route::resource('/buys', BuyController::class);
    Route::get('/indexVencidos', [BuyController::class,'indexVencidos']);
    Route::get('/indexVencidosBaja', [BuyController::class,'indexVencidosBaja']);
    Route::post('/darBaja', [BuyController::class,'darBaja']);
    Route::post('/compraInsert', [BuyController::class,'compraInsert']);

    // Withdrawal Reports (Informes de Bajas)
    Route::get('/withdrawal-reports/all-items', [App\Http\Controllers\WithdrawalReportController::class, 'allItems']);
    Route::get('/withdrawal-reports/search-products', [App\Http\Controllers\WithdrawalReportController::class, 'searchProducts']);
    Route::post('/withdrawal-reports/{id}/close', [App\Http\Controllers\WithdrawalReportController::class, 'close']);
    Route::post('/withdrawal-reports/{id}/send', [App\Http\Controllers\WithdrawalReportController::class, 'send']);
    Route::post('/withdrawal-reports/{id}/reopen', [App\Http\Controllers\WithdrawalReportController::class, 'reopen']);
    Route::patch('/withdrawal-reports/{id}/physical-delivery', [App\Http\Controllers\WithdrawalReportController::class, 'updatePhysicalDelivery'])->whereNumber('id');
    Route::post('/withdrawal-reports/{id}/items', [App\Http\Controllers\WithdrawalReportController::class, 'addItem']);
    Route::put('/withdrawal-reports/{id}/items/{itemId}', [App\Http\Controllers\WithdrawalReportController::class, 'updateItem']);
    Route::delete('/withdrawal-reports/{id}/items/{itemId}', [App\Http\Controllers\WithdrawalReportController::class, 'removeItem']);
    Route::put('/withdrawal-reports/{id}/items-bulk', [App\Http\Controllers\WithdrawalReportController::class, 'updateItemsBulk']);
    Route::get('/withdrawal-reports/central-returns', [App\Http\Controllers\WithdrawalReportController::class, 'getCentralReturns']);
    Route::put('/withdrawal-reports/central-returns/{itemId}', [App\Http\Controllers\WithdrawalReportController::class, 'updateCentralReturn']);
    Route::resource('/withdrawal-reports', App\Http\Controllers\WithdrawalReportController::class);

    Route::post('/salesGasto', [SalesController::class,'salesGasto']);
    Route::post('/searchClient', [ClientController::class,'searchClient']);
    Route::get('/betweenDates/{fechaInicio}/{fechaFin}', [SalesController::class,'betweenDates']);
    Route::get('/dashboard/resumen', [DashboardController::class,'resumen']);
    Route::get('/env', [SalesController::class,'env']);

    Route::get('/historySucursal', [TransferHistoryController::class,'historySucursal']);
    Route::get('/historySucursalProduct', [TransferHistoryController::class,'historySucursalProduct']);

    Route::get('productos/{id}/stock', [ProductController::class, 'verificarStock']);
    Route::post('/verificar-stock-venta', [ProductController::class, 'verificarStockVenta']);

    Route::apiResource('facturas', \App\Http\Controllers\FacturaController::class);
    Route::post('facturas/{factura}/pagar', [\App\Http\Controllers\FacturaController::class, 'registrarPago']);
    Route::get('facturas-resumen', [\App\Http\Controllers\FacturaController::class, 'resumen']);

        // 1. PRIMERO: Las rutas específicas (custom)
        Route::get('pedidos/historial', [PedidoController::class, 'historial']);
        Route::post('pedidos/accion', [PedidoController::class, 'accion']);
        Route::get('pedidos/{id}/detalles', [PedidoController::class, 'detalles']);
        Route::get('pedidos/{id}/modificaciones', [PedidoController::class, 'modificaciones']);
        Route::post('pedidos/{id}/modificar-sucursal', [PedidoController::class, 'modificarPorSucursal']);

        // 2. SEGUNDO: Las rutas de recursos (generales)
        // Esto crea: index, store, show, update, destroy
        Route::apiResource('pedidos', PedidoController::class);

        // Rutas de productos (auxiliares)
        Route::get('products/{id}/stock-sucursales', [PedidoController::class, 'stockSucursales']);
        Route::get('products/{id}/sugerencias-pedido', [PedidoController::class, 'sugerenciasPedido']);

        // CRUD Completo de Vendedores
    Route::get('vendedores', [App\Http\Controllers\VendedorController::class, 'index']); // Listar todos
    Route::post('vendedores', [App\Http\Controllers\VendedorController::class, 'store']); // Crear
    Route::put('vendedores/{id}', [App\Http\Controllers\VendedorController::class, 'update']); // Editar
    Route::delete('vendedores/{id}', [App\Http\Controllers\VendedorController::class, 'destroy']); // Eliminar

    Route::post('vendedores/{id}/toggle', [App\Http\Controllers\VendedorController::class, 'toggleActive']); // Activar/Desactivar
    // Ruta especial para el select del HistorialPedidos (WhatsApp)
    Route::get('vendedores-por-proveedor/{id}', [App\Http\Controllers\VendedorController::class, 'getByProvider']);


    // --- App móvil: gestión de pedidos (para uso futuro del panel) ---
    Route::prefix('app')->group(function () {
        Route::get('pedidos', [AppMovilController::class, 'pedidos']);
        Route::post('pedidos', [AppMovilController::class, 'pedidoStore']);
        Route::post('pedidos/{id}/recuperar', [AppMovilController::class, 'pedidoRecuperar']);
    });

    Route::get('siat/dashboard', [SiatController::class, 'dashboard']);
    Route::get('siat/cuis', [SiatController::class, 'cuisIndex']);
    Route::get('siat/cufds', [SiatController::class, 'cufdIndex']);
    Route::post('siat/cuis/generar', [SiatController::class, 'generarCuis']);
    Route::post('siat/cufds/generar', [SiatController::class, 'generarCufd']);

    Route::get('test-email', function () {
        $to  = 'adimer101@gmail.com';
        $out = [];

        // ── 1. Configuración de correo ──────────────────────────────────────
        $out['1_mail_config'] = [
            'driver'     => config('mail.default'),
            'host'       => config('mail.mailers.smtp.host'),
            'port'       => config('mail.mailers.smtp.port'),
            'encryption' => config('mail.mailers.smtp.encryption'),
            'username'   => config('mail.mailers.smtp.username'),
            'from'       => config('mail.from.address'),
            'from_name'  => config('mail.from.name'),
        ];

        // ── 2. Directorios de storage ────────────────────────────────────────
        $storageDir = storage_path('app/siat/sales');
        $out['2_storage'] = [
            'path'     => $storageDir,
            'exists'   => is_dir($storageDir),
            'writable' => is_writable($storageDir),
        ];

        // ── 3. Extensiones PHP necesarias ────────────────────────────────────
        $out['3_extensiones'] = [
            'gd'      => extension_loaded('gd'),
            'imagick' => extension_loaded('imagick'),
            'dom'     => extension_loaded('dom'),
            'zip'     => extension_loaded('zip'),
            'phar'    => extension_loaded('phar'),
            'openssl' => extension_loaded('openssl'),
        ];

        // ── 4. Test DomPDF ───────────────────────────────────────────────────
        try {
            $pdf = new \Dompdf\Dompdf();
            $pdf->loadHtml('<p>test</p>');
            $pdf->render();
            $out['4_dompdf'] = 'ok';
        } catch (\Throwable $e) {
            $out['4_dompdf'] = 'ERROR: ' . $e->getMessage();
        }

        // ── 5. Test QR code ──────────────────────────────────────────────────
        try {
            \SimpleSoftwareIO\QrCode\Facades\QrCode::format('svg')->size(100)->generate('test');
            $out['5_qrcode'] = 'ok';
        } catch (\Throwable $e) {
            $out['5_qrcode'] = 'ERROR: ' . $e->getMessage();
        }

        // ── 6. Última venta con XML almacenado ───────────────────────────────
        $ultimaVenta = \App\Models\Sales::where('venta', 'F')->latest('id')->first();
        $ventaConXml = null;
        if ($ultimaVenta) {
            $xmlPath = storage_path("app/siat/sales/{$ultimaVenta->id}.xml");
            $out['6_ultima_venta_F'] = [
                'id'          => $ultimaVenta->id,
                'xml_path'    => $xmlPath,
                'xml_existe'  => file_exists($xmlPath),
                'siatEnviado' => (bool) $ultimaVenta->siatEnviado,
                'client_email'=> $ultimaVenta->client?->email ?? '(sin email)',
            ];
            if (file_exists($xmlPath)) {
                $ventaConXml = $ultimaVenta;
            }
        } else {
            $out['6_ultima_venta_F'] = 'No hay ventas con tipo F';
        }

        // ── 7. Envío de FacturaVentaMail (el mismo que usa la venta real) ────
        try {
            if ($ventaConXml) {
                \Illuminate\Support\Facades\Mail::to($to)->send(
                    new \App\Mail\FacturaVentaMail([
                        'sale_id' => $ventaConXml->id,
                        'online'  => (bool) $ventaConXml->siatEnviado,
                    ])
                );
                $out['7_factura_mail'] = "ok — FacturaVentaMail enviado (venta #{$ventaConXml->id})";
            } else {
                \Illuminate\Support\Facades\Mail::raw(
                    'Test simple (sin XML) — ' . now(),
                    fn ($m) => $m->to($to)->subject('Test simple — ' . config('app.name'))
                );
                $out['7_factura_mail'] = 'ok — correo simple enviado (no hay XML disponible)';
            }
        } catch (\Throwable $e) {
            $out['7_factura_mail'] = [
                'error' => $e->getMessage(),
                'class' => get_class($e),
                'file'  => $e->getFile() . ':' . $e->getLine(),
            ];
        }

        $todoOk = !str_contains(json_encode($out), 'ERROR')
               && !isset($out['7_factura_mail']['error']);

        return response()->json(['ok' => $todoOk, 'diagnostico' => $out], $todoOk ? 200 : 500);
    });

});
