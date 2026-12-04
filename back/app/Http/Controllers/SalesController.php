<?php

namespace App\Http\Controllers;

use App\Mail\FacturaEstadoMail;
use App\Mail\FacturaVentaMail;
use App\Models\Agencia;
use App\Models\Buy;
use App\Models\Client;
use App\Models\Detail;
use App\Models\FacturaNumeracion;
use App\Models\Product;
use App\Models\Sales;
use App\Http\Requests\StoreSalesRequest;
use App\Http\Requests\UpdateSalesRequest;
use App\Services\FacturacionSiatService;
use App\Services\PromotionPricingService;
use App\Services\SaleRequestService;
use App\Models\CashClosure;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class SalesController extends Controller
{
    public function __construct(
        private readonly FacturacionSiatService $facturacionService,
        private readonly PromotionPricingService $promotionPricing,
    ) {}

    public function index()
    {
        return Sales::all();
    }

    public function show(Sales $sales)
    {
        return $sales;
    }

    public function destroy(Sales $sales)
    {
        return $sales->delete();
    }

    /**
     * Solo el administrador puede vender a nombre de otra agencia (es el único
     * con el selector habilitado). Para el resto se impone la agencia del
     * usuario: si el navegador manda un id viejo, la venta se registraría en
     * otra sucursal y facturaría donde no corresponde.
     */
    private function agenciaDeLaVenta(Request $request): int
    {
        $usuario = $request->user();

        return (string) $usuario->id === '1' || !$usuario->agencia_id
            ? (int) $request->agencia_id
            : (int) $usuario->agencia_id;
    }

    // ─────────────────────────── Crear venta ───────────────────────────

    public function store(StoreSalesRequest $request)
    {
        $requests = app(SaleRequestService::class);
        if ($previous = $requests->existing($request)) return $previous;
        $isTrae = $request->input('canal_venta') === 'trae';
        $hasCombos = collect($request->products)->contains(fn ($p) => !empty($p['combo_id']));
        if ($hasCombos && (!$isTrae || (float) $request->descuento > 0 || (float) $request->aporte > 0)) {
            return response()->json(['message' => 'Los combos internos se registran como TRAE, con sus precios propios y sin ajustes adicionales.'], 422);
        }
        if ($isTrae && ((float) $request->descuento > 0 || (float) $request->aporte > 0
            || collect($request->products)->contains(fn ($p) => !empty($p['online_order_number'])))) {
            return response()->json(['message' => 'TRAE utiliza su precio propio, sin descuentos adicionales, aportes ni pedidos de otros canales.'], 422);
        }
        DB::beginTransaction();
        try {
            if ($previous = $requests->claim($request)) { DB::commit(); return $previous; }
            // Verificar que la caja esté abierta antes de procesar cualquier venta
            $user = $request->user();
            if ($user && $user->agencia_id && (string)$user->id !== '1') {
                $cajaAbierta = CashClosure::where('agencia_id', $user->agencia_id)
                    ->where('user_id', $user->id)
                    ->where('estado', 'ABIERTO')
                    ->exists();

                if (!$cajaAbierta) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Usted no cuenta con un turno de caja abierto a su nombre. Debe aperturar su turno para vender.',
                    ], 400);
                }
            }

            // Con NIT/CI distinto de 0 la venta se factura, así que necesita un CUFD
            // vigente. El CUFD caduca a diario: si no hay, se pide a SIAT en el
            // momento en lugar de rechazar la venta.
            $seFactura = false;
            if ($request->client['numeroDocumento'] !== '0') {
                $codigoSucursal = (int) (Agencia::find($this->agenciaDeLaVenta($request))?->sucursal ?? 0);
                $seFactura = $codigoSucursal > 0;

                // Sucursal 0 = agencia sin habilitación SIAT: sale como nota de venta.
                if ($codigoSucursal > 0 && !$this->facturacionService->asegurarCufdVigente($codigoSucursal)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'No se pudo obtener un CUFD vigente desde SIAT para esta sucursal. Verifica la conexión con SIAT o genera el CUFD manualmente.',
                    ], 400);
                }
            }

            if ($isTrae) {
                DB::table('trae_settings')->where('id', 1)->lockForUpdate()->first();
                app(\App\Services\TraePricingService::class)->clearCache();
            }
            // Lo primero de la transacción: reservar el número de factura. La
            // fila del contador queda bloqueada hasta el commit, así dos ventas
            // simultáneas no pueden tomar el mismo número; si la venta falla,
            // el rollback devuelve el número al contador.
            $numeroFactura = $seFactura ? FacturaNumeracion::siguiente() : 0;

            $agencia_id = $this->agenciaDeLaVenta($request);
            $orderNumbers = collect($request->products)->pluck('online_order_number')->filter()->unique()->sort()->values();
            $onlineOrders = \App\Models\Order::whereIn('order_number', $orderNumbers)->orderBy('id')->lockForUpdate()->get();
            if ($onlineOrders->count() !== $orderNumbers->count() || $onlineOrders->contains(fn ($order) => in_array($order->status, ['sold', 'cancelled'], true))) {
                throw new \DomainException('Uno de los pedidos online ya fue vendido, cancelado o no existe.');
            }
            $productosProcesados = [];
            $montoBaseCentavos = 0;
            $descuentoProductoCentavos = 0;
            $productIds = collect($request->products)->pluck('id')->sort()->values();
            $comboPrices = app(\App\Services\InternalComboService::class)->resolveLines($request->products, 'cantidadPedida', $isTrae ? 'trae' : 'sucursal', true);
            $requestedQuantities = collect($request->products)->groupBy('id')->map(fn ($rows) => $rows->sum('cantidadPedida'));
            $productosBloqueados = Product::whereIn('id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // La base de datos define el precio unitario efectivo, ya redondeado
            // a Bs 0,10. La canasta y el detalle usan exactamente ese precio.
            foreach ($request->products as $lineIndex => $product) {
                $productModel = $productosBloqueados->get($product['id']);
                if (!$productModel) {
                    throw new \DomainException('Uno de los productos ya no se encuentra disponible.');
                }
                if ($isTrae && $productModel->activo !== 'ACTIVO') {
                    throw new \DomainException('El producto ya no está activo en el catálogo TRAE.');
                }
                $cantidad = (int) $product['cantidadPedida'];
                $campoStock = "cantidadSucursal{$agencia_id}";
                $stockDisponible = (float) ($productModel->getAttribute($campoStock) ?? 0);

                if ($stockDisponible < $requestedQuantities[$productModel->id] || (float) $productModel->cantidad < $requestedQuantities[$productModel->id]) {
                    throw new \DomainException('No hay suficiente stock del producto ' . $productModel->nombre);
                }

                $pricing = $comboPrices[$lineIndex] ?? $this->promotionPricing->resolveSale($productModel, $agencia_id, $product['online_order_number'] ?? null, $isTrae ? 'trae' : 'sucursal');
                if (isset($comboPrices[$lineIndex])) app(\App\Services\InternalComboService::class)->assertPriceAllowed($productModel, $pricing['precio_venta']);
                if (($isTrae || isset($comboPrices[$lineIndex]) || !empty($product['online_order_number'])) && Money::toCents($product['precioVenta']) !== Money::toCents($pricing['precio_venta'])) {
                    throw new \DomainException('El precio '.($isTrae ? 'TRAE' : 'del pedido online').' cambió. Cierre el cobro y vuelva a verificar la canasta antes de pagar.');
                }
                $precioOriginalCentavos = Money::toCents($pricing['precio_original']);
                $precioVenta = $pricing['precio_venta'];
                $precioVentaCentavos = Money::toCents($precioVenta);
                if ($precioVentaCentavos <= 0) {
                    throw new \DomainException('El precio de venta de ' . $productModel->nombre . ' debe ser mayor a 0.');
                }

                $subtotalCentavos = $cantidad * $precioVentaCentavos;
                $descuentoLineaCentavos = $cantidad * max(0, $precioOriginalCentavos - $precioVentaCentavos);
                $montoBaseCentavos += $subtotalCentavos;
                $descuentoProductoCentavos += $descuentoLineaCentavos;

                $productosProcesados[] = [
                    'datos' => $product,
                    'modelo' => $productModel,
                    'cantidad' => $cantidad,
                    'precioVenta' => Money::fromCents($precioVentaCentavos),
                    'subtotal' => Money::fromCents($subtotalCentavos),
                    'pricing' => $pricing,
                ];
            }

            $aporteCentavos = Money::toCents($request->aporte ?? 0);
            $descuentoCentavos = Money::toCents($request->descuento ?? 0);
            if ($descuentoCentavos > $montoBaseCentavos + $aporteCentavos) {
                throw new \DomainException('El descuento no puede ser mayor al total de la venta.');
            }
            $montoCalculadoCentavos = $montoBaseCentavos + $aporteCentavos - $descuentoCentavos;
            $montoTotalCentavos = Money::roundCentsToTenth($montoCalculadoCentavos);
            if ($seFactura && $montoTotalCentavos <= 0) {
                throw new \DomainException('Una factura con NIT/CI no puede quedar en Bs 0,00. Reduce el descuento manual o emite sin NIT.');
            }
            if ($descuentoCentavos > 0 && $aporteCentavos === 0 && $montoBaseCentavos >= $montoTotalCentavos) {
                // La suma de subtotales menos descuentoAdicional debe coincidir
                // exactamente con el total cobrado (redondeado a Bs 0,10) para SIAT.
                $descuentoCentavos = $montoBaseCentavos - $montoTotalCentavos;
                $montoCalculadoCentavos = $montoTotalCentavos;
            }

            $aporte = Money::fromCents($aporteCentavos);
            $descuento = Money::fromCents($descuentoCentavos);
            $montoCalculado = Money::fromCents($montoCalculadoCentavos);
            $montoTotal = Money::fromCents($montoTotalCentavos);
            $ajusteRedondeo = Money::fromCents($montoTotalCentavos - $montoCalculadoCentavos);

            $montoEfectivoVal = 0.0;
            $montoQrVal = 0.0;

            if ($request->metodoPago === 'Personalizado') {
                $montoEfectivoCentavos = Money::toCents($request->montoEfectivo ?? 0);
                $montoQrCentavos = Money::toCents($request->montoQr ?? 0);
                if ($montoEfectivoCentavos + $montoQrCentavos !== $montoTotalCentavos) {
                    throw new \DomainException('La suma del pago en efectivo y QR debe ser igual al total de la venta.');
                }
                $montoEfectivoVal = Money::fromCents($montoEfectivoCentavos);
                $montoQrVal = Money::fromCents($montoQrCentavos);
            } elseif ($request->metodoPago === 'Efectivo') {
                $montoEfectivoVal = $montoTotal;
                $montoQrVal = 0.0;
            } else {
                // 'Qr', 'Tarjeta', 'Transferencia'
                $montoQrVal = $montoTotal;
                $montoEfectivoVal = 0.0;
            }

            $client = $this->insertUpdateClient($request);

            $sale = new Sales();
            if ($comboPrices) $sale->internal_combos = collect($comboPrices)->pluck('combo_snapshot')->unique('combo_grupo')->values()->all();
            if ($isTrae) {
                $percentage = app(\App\Services\TraePricingService::class)->commissionPercentage();
                $sale->canal_venta = 'trae';
                $sale->comision_trae_porcentaje = $percentage;
                $sale->comision_trae_monto = Money::roundToCents($montoTotal * $percentage / 100);
            }
            $sale->fill([
                'numeroFactura' => $numeroFactura,
                'fechaEmision'  => date('Y-m-d H:i:s'),
                'montoTotal'    => $montoTotal,
                'montoCalculado'=> $montoCalculado,
                'ajusteRedondeo'=> $ajusteRedondeo,
                'usuario'       => $request->user()->name,
                'venta'         => 'R',
                'tipoVenta'     => 'Ingreso',
                'metodoPago'    => $request->metodoPago,
                'montoEfectivo' => $montoEfectivoVal,
                'montoQr'       => $montoQrVal,
                'qrId'          => $request->qrId,
                'client_id'     => $client->id,
                'aporte'        => $aporte,
                'descuento'     => $descuento,
                'user_id'       => $request->user()->id,
                'agencia_id'    => $agencia_id,
            ]);
            $sale->save();

            $concepto = '';

            foreach ($productosProcesados as $productoProcesado) {
                $product = $productoProcesado['datos'];
                $productSale = $productoProcesado['modelo'];
                $cantidad = $productoProcesado['cantidad'];
                $precioVenta = $productoProcesado['precioVenta'];
                $detail = new Detail();
                $detail->fill([
                    'cantidad'       => $cantidad,
                    'precioUnitario' => $precioVenta,
                    'precioOriginal' => $productoProcesado['pricing']['precio_original'],
                    'promocion_id' => $productoProcesado['pricing']['promocion_id'],
                    'promocion_nombre' => $productoProcesado['pricing']['promocion_nombre'],
                    'promocion_porcentaje' => $productoProcesado['pricing']['porcentaje'],
                    'subTotal'       => $productoProcesado['subtotal'],
                    'sale_id'        => $sale->id,
                    'descripcion'    => $productSale->nombre,
                    'user_id'        => $request->user()->id,
                    'product_id'     => $productSale->id,
                ] + ($productoProcesado['pricing']['combo_snapshot'] ?? []));
                $detail->save();

                $concepto .= $cantidad . $productSale->nombre . ',';

                $productSale->cantidad -= $cantidad;
                $this->ajustarStockSucursal($productSale, $agencia_id, -$cantidad);
                $productSale->save();

                foreach (($product['buys'] ?? []) as $buy) {
                    if (isset($buy['cantidadAVender']) && $buy['cantidadAVender'] > 0) {
                        $buyModel                   = Buy::lockForUpdate()->findOrFail($buy['id']);
                        $cantidadLote = (float) $buy['cantidadAVender'];
                        if ((int) $buyModel->product_id !== (int) $productSale->id || (float) $buyModel->cantidadVendida < $cantidadLote) {
                            throw new \DomainException('El lote seleccionado ya no tiene stock suficiente para ' . $productSale->nombre . '.');
                        }
                        $buyModel->cantidadVendida -= $cantidadLote;
                        $buyModel->save();
                    }
                }
            }

            $sale->concepto           = rtrim($concepto, ',');
            $sale->descuento_producto = Money::fromCents($descuentoProductoCentavos);
            $sale->online_orders = $onlineOrders->map(fn ($order) => [
                'id' => $order->id, 'number' => $order->order_number, 'source' => $order->source,
            ])->values()->all();
            $sale->save();

            foreach ($onlineOrders as $onlineOrder) {
                $onlineOrder->status = 'sold';
                $onlineOrder->meta = array_merge($onlineOrder->meta ?? [], ['sale_id' => $sale->id]);
                $onlineOrder->save();
            }

            $requests->record($request, $sale->id);
            DB::commit();
        } catch (\Illuminate\Validation\ValidationException $e) {
            DB::rollBack();
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (\DomainException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            DB::rollBack();
            throw $e;
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 500);
        }

        // SIAT y correo fuera de la transacción; un fallo no cancela la venta
        $warning = null;
        try {
            $online = $this->facturacionService->procesar($sale);
            if ($sale->venta === 'F' && (int) $sale->numeroFactura > 0) $this->enviarCorreoFactura($sale, $online);
        } catch (\Throwable $e) {
            error_log('Venta ya registrada #'.$sale->id.': error posterior al guardado: '.$e->getMessage());
            $warning = 'La venta ya está registrada. La facturación requiere revisión en Movimientos; no vuelva a registrar la venta.';
        }
        $requests->finish($request, $warning);

        $result = Sales::with(['details.product', 'client', 'agencia'])->findOrFail($sale->id);
        $result->setAttribute('procesamiento_pendiente', false);
        $result->setAttribute('advertencia_procesamiento', $warning);
        return $result;
    }

    public function requestStatus(Request $request, string $id) { return app(SaleRequestService::class)->status($request, $id); }

    // ─────────────────────────── Actualizar venta ───────────────────────────

    public function update(UpdateSalesRequest $request, Sales $sale)
    {
        if ($sale->canal_venta === 'trae' || !empty($sale->internal_combos)) {
            return response()->json(['message' => 'Para corregir una venta TRAE, anúlela y registre una nueva con los precios vigentes.'], 422);
        }
        try {
            DB::beginTransaction();
            $agencia_id = $sale->agencia_id;

            // Restaurar stock anterior
            foreach ($sale->details as $detail) {
                $product            = Product::find($detail->product_id);
                $product->cantidad += $detail->cantidad;
                $this->ajustarStockSucursal($product, $agencia_id, $detail->cantidad);
                $product->save();
            }

            Detail::whereSaleId($sale->id)->delete();

            $montoCalculadoCentavos = 0;
            $concepto   = '';

            foreach ($request->details as $product) {
                $precioUnitario = Money::roundToCents($product['precioUnitario']);
                $subTotalCentavos = Money::toCents((float) $product['cantidad'] * $precioUnitario);
                $subTotal = Money::fromCents($subTotalCentavos);
                $concepto   .= $product['cantidad'] . $product['descripcion'] . ',';
                $montoCalculadoCentavos += $subTotalCentavos;

                $detail = new Detail();
                $detail->fill([
                    'cantidad'       => $product['cantidad'],
                    'precioUnitario' => $precioUnitario,
                    'subTotal'       => $subTotal,
                    'sale_id'        => $sale->id,
                    'descripcion'    => $product['descripcion'],
                    'user_id'        => $request->user()->id,
                    'product_id'     => $product['product_id'],
                ]);
                $detail->save();

                $productSale            = Product::find($product['product_id']);
                $productSale->cantidad -= $product['cantidad'];
                $this->ajustarStockSucursal($productSale, $agencia_id, -$product['cantidad']);
                $productSale->save();
            }

            $montoTotalCentavos = Money::roundCentsToTenth($montoCalculadoCentavos);
            $sale->montoCalculado = Money::fromCents($montoCalculadoCentavos);
            $sale->ajusteRedondeo = Money::fromCents($montoTotalCentavos - $montoCalculadoCentavos);
            $sale->montoTotal = Money::fromCents($montoTotalCentavos);
            $sale->concepto   = rtrim($concepto, ',');
            $sale->modificado = 'SI';
            $sale->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    // ─────────────────────────── Anular venta ───────────────────────────

    public function salesAnular($id, Request $request)
    {
        try {
            $sale = DB::transaction(function () use ($id) {
                $sale = Sales::lockForUpdate()->findOrFail($id);
                if ($sale->estado === 'ANULADO') {
                    throw new \RuntimeException('Esta venta ya está anulada.');
                }
                // Metadata lookup also supports online sales recorded before this migration.
                $orders = \App\Models\Order::where('meta->sale_id', $sale->id)
                    ->orderBy('id')->lockForUpdate()->get();
                $this->facturacionService->anular($sale);
                $sale->estado = 'ANULADO';
                if (!$sale->online_orders && $orders->isNotEmpty()) {
                    $sale->online_orders = $orders->map(fn ($order) => [
                        'id' => $order->id, 'number' => $order->order_number, 'source' => $order->source,
                    ])->values()->all();
                }
                $sale->save();
                if ($sale->tipoVenta === 'Ingreso') {
                    foreach (Detail::whereSaleId($id)->orderBy('product_id')->get() as $detail) {
                        $product = Product::lockForUpdate()->findOrFail($detail->product_id);
                        $product->cantidad += $detail->cantidad;
                        $this->ajustarStockSucursal($product, $sale->agencia_id, $detail->cantidad);
                        $product->save();
                    }
                }
                foreach ($orders as $order) {
                    if ($order->status !== 'sold') continue;
                    $meta = $order->meta ?? [];
                    unset($meta['sale_id']);
                    $meta['cancelled_sale_id'] = $sale->id;
                    $order->meta = $meta;
                    $order->status = 'pending';
                    $order->save();
                }
                return $sale;
            });
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $this->enviarCorreoEstado($sale, 'anulacion');
        return response()->json(['message' => 'Venta anulada; stock devuelto y pedidos online reabiertos.']);
    }

    // ─────────────────────────── Revertir anulación ───────────────────────────

    public function salesRevertir($id)
    {
        DB::beginTransaction();
        $sale = Sales::lockForUpdate()->find($id);

        if (!$sale) {
            DB::rollBack();
            return response()->json(['message' => 'Venta no encontrada'], 404);
        }

        if ($sale->estado !== 'ANULADO') {
            DB::rollBack();
            return response()->json(['message' => 'La venta no está anulada'], 422);
        }

        $orderIds = collect($sale->online_orders ?? [])->pluck('id');
        $orders = \App\Models\Order::whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get();
        if ($orders->count() !== $orderIds->count() || $orders->contains(fn ($order) =>
            $order->status !== 'pending' || (int) ($order->meta['cancelled_sale_id'] ?? 0) !== (int) $sale->id)) {
            DB::rollBack();
            return response()->json(['message' => 'El pedido ya se vendió nuevamente o cambió de estado. No se puede revertir esta anulación.'], 422);
        }
        // Validate the complete quantity per product before touching SIAT or stock.
        // A product can appear in several combos and also as a loose item.
        $quantities = $sale->tipoVenta === 'Ingreso'
            ? Detail::whereSaleId($id)->get()->groupBy('product_id')->map(fn ($rows) => $rows->sum('cantidad'))
            : collect();
        $products = Product::whereIn('id', $quantities->keys())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($quantities as $productId => $quantity) {
            $product = $products->get($productId);
            if (!$product || (float) $product->cantidad < $quantity
                || (float) ($product->{'cantidadSucursal'.$sale->agencia_id} ?? 0) < $quantity) {
                DB::rollBack();
                return response()->json(['message' => 'Stock insuficiente para reactivar la venta. Revisa los productos y la sucursal.'], 422);
            }
        }
        try {
            $this->facturacionService->revertirAnulacion($sale);
        } catch (\RuntimeException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $sale->estado = 'ACTIVO';
        $sale->save();

        foreach ($quantities as $productId => $quantity) {
            $product = $products->get($productId);
            $product->cantidad -= $quantity;
            $this->ajustarStockSucursal($product, $sale->agencia_id, -$quantity);
            $product->save();
        }

        foreach ($orders as $order) {
            $meta = $order->meta ?? [];
            $meta['sale_id'] = $sale->id;
            unset($meta['cancelled_sale_id']);
            $order->meta = $meta;
            $order->status = 'sold';
            $order->save();
        }
        DB::commit();
        $this->enviarCorreoEstado($sale, 'reversion');
    }

    // ─────────────────────────── Envío por paquete ───────────────────────────

    public function salesEnviarPaquete($id)
    {
        $sale = Sales::find($id);

        if (!$sale) {
            return response()->json(['message' => 'Venta no encontrada'], 404);
        }

        if ($sale->siatEnviado) {
            return response()->json(['message' => 'La factura ya fue enviada a SIAT'], 422);
        }

        if ($sale->estado === 'ANULADO') {
            return response()->json(['message' => 'No se puede enviar una factura anulada'], 422);
        }

        try {
            $this->facturacionService->enviarPaquete($sale);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Factura enviada y validada correctamente en SIAT']);
    }

    // ─────────────────────────── Gastos ───────────────────────────

    public function salesGasto(StoreSalesRequest $request)
    {
        if ($request->concepto == '') {
            $numeroGasto       = Sales::where('tipoVenta', 'Egreso')->count();
            $request->concepto = 'Gasto ' . ($numeroGasto + 1);
        }

        $montoEfectivoVal = 0.0;
        $montoQrVal = 0.0;
        if ($request->metodoPago === 'Efectivo') {
            $montoEfectivoVal = (double) $request->montoTotal;
        } else {
            $montoQrVal = (double) $request->montoTotal;
        }

        $sale = new Sales();
        $sale->fill([
            'numeroFactura' => 0,
            'fechaEmision'  => date('Y-m-d H:i:s'),
            'montoTotal'    => $request->montoTotal,
            'usuario'       => $request->user()->name,
            'concepto'      => $request->concepto,
            'tipoVenta'     => 'Egreso',
            'metodoPago'    => $request->metodoPago,
            'montoEfectivo' => $montoEfectivoVal,
            'montoQr'       => $montoQrVal,
            'client_id'     => $request->client_id == 0 ? null : $request->client_id,
            'user_id'       => $request->user()->id,
        ]);
        $sale->save();

        $detail = new Detail();
        $detail->fill([
            'cantidad'       => 1,
            'precioUnitario' => $request->montoTotal,
            'subTotal'       => $request->montoTotal,
            'sale_id'        => $sale->id,
            'descripcion'    => $request->concepto,
            'user_id'        => $request->user()->id,
        ]);
        $detail->save();

        return Sales::with(['details', 'client', 'agencia'])->find($sale->id);
    }

    // ─────────────────────────── Reportes ───────────────────────────

    /**
     * Normaliza la fecha que llega por URL a 'Y-m-d H:i:s'.
     * El front envía inputs datetime-local ('2026-09-11T19:02'), por lo que no se
     * puede concatenar la hora a ciegas: quedaría '2026-09-11T19:02 23:59:59',
     * que MySQL no interpreta y hace que la consulta no devuelva ninguna fila.
     */
    private function normalizarFechaFiltro($valor, bool $finDeRango): string
    {
        $valor = trim(str_replace('T', ' ', (string) $valor));

        try {
            $fecha = Carbon::parse($valor);
        } catch (\Throwable $e) {
            $fecha = Carbon::now();
        }

        // Solo fecha (sin hora): se cubre el día completo
        if (!preg_match('/\d{1,2}:\d{2}/', $valor)) {
            return ($finDeRango ? $fecha->endOfDay() : $fecha->startOfDay())->format('Y-m-d H:i:s');
        }

        // Fecha con hora pero sin segundos: el límite final llega hasta el segundo 59
        if ($finDeRango && !preg_match('/\d{1,2}:\d{2}:\d{2}/', $valor)) {
            $fecha->second(59);
        }

        return $fecha->format('Y-m-d H:i:s');
    }

    public function betweenDates($fechaInicio, $fechaFin, Request $request)
    {
        $fechaInicio = $this->normalizarFechaFiltro($fechaInicio, false);
        $fechaFin    = $this->normalizarFechaFiltro($fechaFin, true);

        $query = Sales::whereBetween('fechaEmision', [$fechaInicio, $fechaFin])
            ->with(['details', 'client', 'user', 'agencia'])
            ->orderBy('fechaEmision', 'desc');

        if ($request->agencia && $request->agencia != 0) {
            $query->where('agencia_id', $request->agencia);
        }
        if ($request->user && $request->user != 0) {
            $query->where('user_id', $request->user);
        }

        return $query->get();
    }

    public function reportTotal($fechaInicio, $fechaFin)
    {
        return Sales::whereBetween('fechaEmision', [$this->normalizarFechaFiltro($fechaInicio, false), $this->normalizarFechaFiltro($fechaFin, true)])
            ->where('estado', '!=', 'ANULADO')
            ->with('user')
            ->get();
    }

    public function reportTotalIngreso($fechaInicio, $fechaFin)
    {
        return Sales::whereBetween('fechaEmision', [$this->normalizarFechaFiltro($fechaInicio, false), $this->normalizarFechaFiltro($fechaFin, true)])
            ->where('estado', '!=', 'ANULADO')
            ->where('tipoVenta', 'Ingreso')
            ->with('user')
            ->get();
    }

    public function reportTotalEgreso($fechaInicio, $fechaFin)
    {
        return Sales::whereBetween('fechaEmision', [$this->normalizarFechaFiltro($fechaInicio, false), $this->normalizarFechaFiltro($fechaFin, true)])
            ->where('estado', '!=', 'ANULADO')
            ->where('tipoVenta', 'Egreso')
            ->with('user')
            ->get();
    }

    public function topSellers(Request $request)
    {
        $days      = max((int) $request->get('days', 1), 1);
        $agenciaId = $request->get('agencia_id');
        $start     = Carbon::now()->subDays($days - 1)->startOfDay();
        $end       = Carbon::now()->endOfDay();

        $base = DB::table('details as d')
            ->join('sales as s', 's.id', '=', 'd.sale_id')
            ->whereBetween('s.fechaEmision', [$start, $end])
            ->where('s.estado', '!=', 'ANULADO')
            ->where('s.tipoVenta', 'Ingreso');

        if (!empty($agenciaId)) {
            $base->where('s.agencia_id', $agenciaId);
        }

        $rows = $base
            ->select('d.product_id', DB::raw('SUM(d.cantidad) as cantidad_total'))
            ->groupBy('d.product_id')
            ->orderByDesc('cantidad_total')
            ->limit(20)
            ->get();

        if ($rows->isEmpty()) {
            return response()->json([]);
        }

        $ids      = $rows->pluck('product_id')->all();
        $products = Product::query()
            ->whereIn('id', $ids)
            ->select('id', 'nombre', 'imagen', 'precio', 'porcentaje', 'cantidad', 'category_id')
            ->get()
            ->map(function ($p) {
                if (!$p->imagen || !file_exists(public_path('/images/' . $p->imagen))) {
                    $p->imagen = 'productDefault.jpg';
                }
                return $p;
            })
            ->keyBy('id');

        return response()->json(
            $rows->map(function ($r) use ($products, $agenciaId) {
                $p = $products[$r->product_id] ?? null;
                if (!$p) {
                    return null;
                }

                $pricing = $this->promotionPricing->resolve(
                    $p,
                    'web',
                    $agenciaId ? (int) $agenciaId : null
                );
                $precio = $pricing['precio_venta'];
                $precioNormal = $pricing['porcentaje'] > 0 ? $pricing['precio_original'] : null;

                return [
                    'id'           => (int) $p->id,
                    'nombre'       => $p->nombre,
                    'imagen'       => $p->imagen ?: 'productDefault.jpg',
                    'precio'       => number_format($precio, 2, '.', ''),
                    'precioNormal' => $precioNormal ? number_format($precioNormal, 2, '.', '') : null,
                    'porcentaje'   => (float) $pricing['porcentaje'],
                    'promocionId'  => $pricing['promocion_id'],
                    'promocion'    => $pricing['promocion_nombre'],
                    'cantidad'     => (int) ($p->cantidad ?? 0),
                    'vendido'      => (int) $r->cantidad_total,
                ];
            })->filter()->values()
        );
    }

    // ─────────────────────────── Helpers ───────────────────────────

    private function enviarCorreoFactura(Sales $sale, bool $online): void
    {
        try {
            $sale->loadMissing('client');
            $email = $sale->client?->email;
            if ($email) {
                Mail::to($email)->send(new FacturaVentaMail([
                    'sale_id' => $sale->id,
                    'online'  => $online,
                ]));
            }
        } catch (\Throwable $e) {
            error_log('Error enviando correo factura: ' . $e->getMessage());
        }
    }

    private function enviarCorreoEstado(Sales $sale, string $tipo): void
    {
        try {
            $sale->loadMissing('client');
            $email = $sale->client?->email;
            if ($email) {
                Mail::to($email)->send(new FacturaEstadoMail($sale, $tipo));
            }
        } catch (\Throwable $e) {
            error_log("Error enviando correo {$tipo}: " . $e->getMessage());
        }
    }

    private function ajustarStockSucursal(Product $product, int $agenciaId, float $delta): void
    {
        if ($agenciaId < 1) {
            return;
        }
        $field   = "cantidadSucursal{$agenciaId}";
        $current = (float) $product->getAttribute($field);
        if ($current !== null) {
            $product->setAttribute($field, $current + $delta);
        }
    }

    public function insertUpdateClient(StoreSalesRequest $request): Client
    {
        $complemento = $request->client['complemento'] ?? '';

        $query = Client::where('numeroDocumento', $request->client['numeroDocumento'])
            ->where('complemento', $complemento);

        if ($query->exists()) {
            $client                              = $query->first();
            $client->nombreRazonSocial           = $request->client['nombreRazonSocial'];
            $client->codigoTipoDocumentoIdentidad = $request->client['codigoTipoDocumentoIdentidad'];
            $client->email                       = $request->client['email'];
            $client->save();
            return $client;
        }

        $client                              = new Client();
        $client->nombreRazonSocial           = $request->client['nombreRazonSocial'];
        $client->codigoTipoDocumentoIdentidad = $request->client['codigoTipoDocumentoIdentidad'];
        $client->numeroDocumento             = $request->client['numeroDocumento'];
        $client->complemento                 = strtoupper($complemento);
        $client->email                       = $request->client['email'];
        $client->save();

        return $client;
    }
}
