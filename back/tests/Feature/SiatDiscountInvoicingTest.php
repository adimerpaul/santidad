<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Mail\FacturaVentaMail;
use App\Models\Cufd;
use App\Models\Cuis;
use App\Models\Detail;
use App\Models\Sales;
use App\Models\User;
use App\Services\FacturacionSiatService;
use App\Services\SiatCodeService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiatDiscountInvoicingTest extends TestCase
{
    /** @var int[] */
    private array $createdSaleIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'siat_discount_test',
            'database.connections.siat_discount_test' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
            'cache.default' => 'array',
            'siat.nit' => '123456789',
            'siat.codigo_sistema' => 'TESTSYS',
            'siat.codigo_modalidad' => 2,
            'siat.codigo_ambiente' => 2,
            'siat.xsd_path' => resource_path('siat/facturaComputarizadaCompraVenta.xsd'),
        ]);

        DB::purge('siat_discount_test');
        Cache::flush();

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->integer('agencia_id')->default(1);
            $t->timestamps();
        });
        Schema::create('agencias', function (Blueprint $t) {
            $t->id();
            $t->string('nombre');
            $t->string('status')->default('ACTIVO');
            $t->integer('sucursal')->default(1);
            $t->string('direccion')->nullable();
            $t->string('telefono')->nullable();
        });
        foreach (['categories', 'subcategories'] as $name) {
            Schema::create($name, function (Blueprint $t) {
                $t->id();
                $t->string('name');
            });
        }
        Schema::create('products', function (Blueprint $t) {
            $t->id();
            $t->string('nombre');
            $t->string('barra')->nullable();
            $t->string('composicion')->nullable();
            $t->string('marca')->nullable();
            $t->string('imagen')->nullable();
            $t->string('activo')->default('ACTIVO');
            $t->decimal('precio', 10, 2);
            $t->decimal('costo', 10, 2)->default(0);
            $t->decimal('porcentaje', 5, 2)->default(8);
            $t->integer('category_id')->nullable();
            $t->integer('subcategory_id')->nullable();
            $t->boolean('en_oferta')->default(false);
            $t->string('actividadEconomica')->nullable();
            $t->string('codigoProductoSin')->nullable();
            $t->integer('cantidad')->default(20);
            $t->integer('cantidadSucursal1')->default(20);
            $t->integer('cantidadSucursal2')->default(20);
            $t->integer('cantidadAlmacen')->default(0);
            $t->timestamps();
        });
        Schema::create('buys', function (Blueprint $t) {
            $t->id();
            $t->integer('product_id');
            $t->string('lote');
            $t->decimal('price');
            $t->date('dateExpiry');
            $t->integer('cantidadVendida');
            $t->timestamps();
            $t->softDeletes();
        });

        foreach ([
            '2023_05_21_091135_create_clients_table.php',
            '2023_05_21_091136_create_sales_table.php',
            '2023_05_21_171231_create_details_table.php',
            '2025_10_18_152547_create_orders_table.php',
            '2025_10_18_152820_create_order_items_table.php',
            '2026_05_05_051912_create_siat_envios_table.php',
            '2026_09_07_000000_add_rounding_fields_to_sales_and_orders.php',
            '2026_09_08_000002_create_promotions_tables.php',
            '2026_09_08_000003_add_promotion_snapshot_to_sale_details.php',
            '2026_09_08_000004_add_mostrar_en_ofertas_to_promotions_table.php',
            '2026_10_13_000001_add_online_orders_to_sales.php',
            '2026_10_13_000003_create_factura_numeraciones_table.php',
            '2026_10_29_000001_create_trae_pricing.php',
            '2026_10_29_000003_add_validity_to_trae_discount_rules.php',
            '2026_10_29_000004_create_internal_combos.php',
            '2026_10_30_000001_add_price_source_to_trae_settings.php',
            '2026_10_30_000002_create_sale_requests.php',
            '2026_11_05_000001_add_replaceable_internal_combo_item.php',
        ] as $migration) {
            (require database_path('migrations/' . $migration))->up();
        }

        Schema::table('sales', function (Blueprint $t) {
            $t->decimal('descuento', 11, 2)->default(0);
            $t->decimal('descuento_producto', 11, 2)->default(0);
            $t->decimal('montoEfectivo', 11, 2)->nullable();
            $t->decimal('montoQr', 11, 2)->nullable();
            $t->string('qrId')->nullable();
            $t->dateTime('fechaEnvioFactura')->nullable();
            $t->softDeletes();
        });

        Schema::create('cuis', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 50);
            $t->dateTime('fechaVigencia')->nullable();
            $t->dateTime('fechaCreacion')->nullable();
            $t->integer('codigoPuntoVenta')->default(0);
            $t->integer('codigoSucursal')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('cufds', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 255);
            $t->string('codigoControl', 100)->nullable();
            $t->string('direccion')->nullable();
            $t->dateTime('fechaVigencia')->nullable();
            $t->dateTime('fechaCreacion')->nullable();
            $t->integer('codigoPuntoVenta')->default(0);
            $t->integer('codigoSucursal')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        Schema::create('cash_closures', function (Blueprint $t) {
            $t->id();
            $t->integer('agencia_id');
            $t->integer('user_id');
            $t->string('estado')->default('ABIERTO');
            $t->timestamps();
        });

        DB::table('users')->insert([
            'id'         => 1,
            'name'       => 'Admin Test',
            'email'      => 'admin@test.local',
            'agencia_id' => 1,
        ]);
        DB::table('agencias')->insert([
            ['id' => 1, 'nombre' => 'SANTIDAD-DIVINA S.R.L. 1', 'status' => 'ACTIVO', 'sucursal' => 1, 'direccion' => 'Velazco Galvarro', 'telefono' => '123456'],
            ['id' => 2, 'nombre' => 'SUCURSAL SIN SIAT', 'status' => 'ACTIVO', 'sucursal' => 0, 'direccion' => 'Sin SIAT', 'telefono' => '000000'],
        ]);
        DB::table('categories')->insert(['id' => 1, 'name' => 'Dermatologia']);
        DB::table('subcategories')->insert(['id' => 1, 'name' => 'Solar']);

        // Product 1: precio normal 57.33, promocion 15% => 48.7305 -> 48.70 efectivo (como FIGUVIT)
        DB::table('products')->insert([
            'id'         => 1,
            'nombre'     => 'FIGUVIT 100 MG X 50 COMP-LORO',
            'precio'     => 57.33,
            'costo'      => 35.00,
            'porcentaje' => 15,
            'category_id' => 1,
            'subcategory_id' => 1,
            'cantidad'   => 20,
            'cantidadSucursal1' => 20,
            'cantidadSucursal2' => 20,
        ]);

        DB::table('promotions')->insert([
            'id'           => 1,
            'nombre'       => 'Promo 15%',
            'alcance'      => 'TODAS_CATEGORIAS',
            'porcentaje'   => 15,
            'activo'       => true,
            'permanente'   => true,
            'todas_agencias' => true,
            'canal_fisico' => true,
            'canal_web'    => true,
            'canal_app'    => true,
        ]);

        DB::table('cash_closures')->insert([
            'agencia_id' => 1,
            'user_id'    => 1,
            'estado'     => 'ABIERTO',
        ]);

        Cuis::create([
            'codigo'           => '3D6DAE4A',
            'fechaVigencia'    => Carbon::now()->addMonths(6),
            'fechaCreacion'    => Carbon::now(),
            'codigoSucursal'   => 1,
            'codigoPuntoVenta' => 0,
        ]);

        Cufd::create([
            'codigo'           => 'CUFDTEST1234567890',
            'codigoControl'    => 'AB12CD34EF',
            'direccion'        => 'http://localhost',
            'fechaVigencia'    => Carbon::now()->endOfDay(),
            'fechaCreacion'    => Carbon::now(),
            'codigoSucursal'   => 1,
            'codigoPuntoVenta' => 0,
        ]);

        $this->actingAs(User::findOrFail(1), 'sanctum');
    }

    protected function tearDown(): void
    {
        foreach ($this->createdSaleIds as $id) {
            @unlink(storage_path("app/siat/sales/{$id}.xml"));
            @unlink(storage_path("app/siat/sales/{$id}.xml.gz"));
            @unlink(storage_path("app/siat/sales/{$id}.pdf"));
        }
        parent::tearDown();
    }

    public function test_store_reconciles_manual_discount_cent_difference_and_validates_siat_xml(): void
    {
        $capturedPayload = null;
        $this->mock(SiatCodeService::class, function ($mock) use (&$capturedPayload) {
            $mock->shouldReceive('recepcionFactura')->once()->andReturnUsing(function ($payload) use (&$capturedPayload) {
                $capturedPayload = $payload;
                return [
                    'RespuestaServicioFacturacion' => [
                        'transaccion'     => true,
                        'codigoRecepcion' => 'REC-SIAT-11898',
                    ],
                ];
            });
        });

        $response = $this->postJson('/api/sales', [
            'request_id' => (string) Str::uuid(),
            'agencia_id' => 1,
            'metodoPago' => 'Qr',
            'qr'         => 'Si',
            'qrId'       => '26120401016635119947',
            'descuento'  => 5.73,
            'aporte'     => 0,
            'client'     => [
                'numeroDocumento'              => '3692217',
                'complemento'                  => '',
                'nombreRazonSocial'            => 'PACIENTE TEST',
                'codigoTipoDocumentoIdentidad' => 1,
                'email'                        => '',
            ],
            'products' => [
                [
                    'id'             => 1,
                    'cantidadPedida' => 1,
                    'precioVenta'    => 48.70,
                ],
            ],
        ]);

        $response->assertOk();
        $saleId = (int) $response->json('id');
        $this->createdSaleIds[] = $saleId;

        $sale = Sales::findOrFail($saleId);
        $this->assertSame('F', $sale->venta);
        $this->assertTrue((bool) $sale->siatEnviado);
        $this->assertSame('REC-SIAT-11898', $sale->codigoRecepcion);
        $this->assertEqualsWithDelta(43.00, (float) $sale->montoTotal, 0.001);
        $this->assertEqualsWithDelta(43.00, (float) $sale->montoCalculado, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $sale->ajusteRedondeo, 0.001);
        $this->assertEqualsWithDelta(5.70, (float) $sale->descuento, 0.001);
        $this->assertEqualsWithDelta(8.63, (float) $sale->descuento_producto, 0.001);
        $this->assertEqualsWithDelta(43.00, (float) $sale->montoQr, 0.001);

        $this->assertNotNull($capturedPayload);
        $xmlContent = gzdecode($capturedPayload['archivo']);
        $xml = simplexml_load_string($xmlContent);
        $this->assertSame('48.70', (string) $xml->detalle[0]->subTotal);
        $this->assertSame('5.70', (string) $xml->cabecera->descuentoAdicional);
        $this->assertSame('43.00', (string) $xml->cabecera->montoTotal);
        $this->assertSame('43.00', (string) $xml->cabecera->montoTotalSujetoIva);
        $this->assertSame('43.00', (string) $xml->cabecera->montoTotalMoneda);
    }

    public function test_enviar_paquete_repairs_historical_pending_invoice_with_rounding_mismatch(): void
    {
        $clientId = DB::table('clients')->insertGetId([
            'nombreRazonSocial'            => 'PACIENTE HISTORIAL',
            'numeroDocumento'              => '3692217',
            'codigoTipoDocumentoIdentidad' => 1,
            'complemento'                  => '',
        ]);

        $sale = Sales::create([
            'numeroFactura'    => 11898,
            'codigoSucursal'   => 1,
            'codigoPuntoVenta' => 0,
            'fechaEmision'     => Carbon::now()->format('Y-m-d H:i:s'),
            'montoTotal'       => 43.00,
            'montoCalculado'   => 42.97,
            'ajusteRedondeo'   => 0.03,
            'usuario'          => 'DRA. TEST',
            'concepto'         => '1FIGUVIT 100 MG X 50 COMP-LORO',
            'siatEnviado'      => false,
            'tipoVenta'        => 'Ingreso',
            'metodoPago'       => 'Qr',
            'montoEfectivo'    => 0.00,
            'montoQr'          => 43.00,
            'venta'            => 'F',
            'aporte'           => 0.00,
            'descuento'        => 5.73,
            'descuento_producto' => 8.63,
            'estado'           => 'ACTIVO',
            'user_id'          => 1,
            'agencia_id'       => 1,
            'client_id'        => $clientId,
        ]);
        $this->createdSaleIds[] = $sale->id;

        Detail::create([
            'sale_id'        => $sale->id,
            'product_id'     => 1,
            'descripcion'    => 'FIGUVIT 100 MG X 50 COMP-LORO',
            'cantidad'       => 1,
            'precioUnitario' => 48.70,
            'subTotal'       => 48.70,
            'user_id'        => 1,
        ]);

        $capturedPayload = null;
        $this->mock(SiatCodeService::class, function ($mock) use (&$capturedPayload) {
            $mock->shouldReceive('recepcionFactura')->once()->andReturnUsing(function ($payload) use (&$capturedPayload) {
                $capturedPayload = $payload;
                return [
                    'RespuestaServicioFacturacion' => [
                        'transaccion'     => true,
                        'codigoRecepcion' => 'REC-PAQUETE-11898',
                    ],
                ];
            });
        });

        app(FacturacionSiatService::class)->enviarPaquete($sale);

        $sale->refresh();
        $this->assertTrue((bool) $sale->siatEnviado);
        $this->assertSame('REC-PAQUETE-11898', $sale->codigoRecepcion);

        $xml = simplexml_load_string(gzdecode($capturedPayload['archivo']));
        $this->assertSame('48.70', (string) $xml->detalle[0]->subTotal);
        $this->assertSame('5.70', (string) $xml->cabecera->descuentoAdicional);
        $this->assertSame('43.00', (string) $xml->cabecera->montoTotal);
    }

    public function test_zero_total_invoice_is_rejected_with_nit_but_allowed_without_nit(): void
    {
        $this->mock(SiatCodeService::class, function ($mock) {
            $mock->shouldReceive('recepcionFactura')->never();
        });

        $withNit = $this->postJson('/api/sales', [
            'request_id' => (string) Str::uuid(),
            'agencia_id' => 1,
            'metodoPago' => 'Efectivo',
            'descuento'  => 48.70,
            'aporte'     => 0,
            'client'     => [
                'numeroDocumento'              => '3692217',
                'complemento'                  => '',
                'nombreRazonSocial'            => 'PACIENTE TEST',
                'codigoTipoDocumentoIdentidad' => 1,
                'email'                        => '',
            ],
            'products' => [
                ['id' => 1, 'cantidadPedida' => 1, 'precioVenta' => 48.70],
            ],
        ]);

        $withNit->assertStatus(422)
            ->assertJsonFragment([
                'message' => 'Una factura con NIT/CI no puede quedar en Bs 0,00. Reduce el descuento manual o emite sin NIT.',
            ]);
        $this->assertSame(0, Sales::count());

        $withoutNit = $this->postJson('/api/sales', [
            'request_id' => (string) Str::uuid(),
            'agencia_id' => 1,
            'metodoPago' => 'Efectivo',
            'descuento'  => 48.70,
            'aporte'     => 0,
            'client'     => [
                'numeroDocumento'              => '0',
                'complemento'                  => '',
                'nombreRazonSocial'            => 'SIN NOMBRE',
                'codigoTipoDocumentoIdentidad' => 1,
                'email'                        => '',
            ],
            'products' => [
                ['id' => 1, 'cantidadPedida' => 1, 'precioVenta' => 48.70],
            ],
        ]);

        $withoutNit->assertOk();
        $sale = Sales::findOrFail((int) $withoutNit->json('id'));
        $this->assertSame('R', $sale->venta);
        $this->assertEqualsWithDelta(0.00, (float) $sale->montoTotal, 0.001);
        $this->assertEqualsWithDelta(48.70, (float) $sale->descuento, 0.001);
    }

    public function test_aporte_positive_is_never_altered(): void
    {
        $this->mock(SiatCodeService::class, function ($mock) {
            $mock->shouldReceive('recepcionFactura')->never();
        });

        $response = $this->postJson('/api/sales', [
            'request_id' => (string) Str::uuid(),
            'agencia_id' => 2, // sucursal 0 => nota, verifica matemática pura sin interferencia
            'metodoPago' => 'Efectivo',
            'descuento'  => 5.73,
            'aporte'     => 1.50,
            'client'     => [
                'numeroDocumento'              => '0',
                'complemento'                  => '',
                'nombreRazonSocial'            => 'SIN NOMBRE',
                'codigoTipoDocumentoIdentidad' => 1,
                'email'                        => '',
            ],
            'products' => [
                ['id' => 1, 'cantidadPedida' => 1, 'precioVenta' => 48.70],
            ],
        ]);

        $response->assertOk();
        $sale = Sales::findOrFail((int) $response->json('id'));
        $this->assertEqualsWithDelta(1.50, (float) $sale->aporte, 0.001);
        $this->assertEqualsWithDelta(5.73, (float) $sale->descuento, 0.001);
        $this->assertEqualsWithDelta(44.47, (float) $sale->montoCalculado, 0.001);
        $this->assertEqualsWithDelta(44.50, (float) $sale->montoTotal, 0.001);
        $this->assertEqualsWithDelta(0.03, (float) $sale->ajusteRedondeo, 0.001);
    }

    public function test_mail_pdf_html_and_dashboard_do_not_hide_or_double_subtract_discount(): void
    {
        $this->mock(SiatCodeService::class, function ($mock) {
            $mock->shouldReceive('recepcionFactura')->once()->andReturn([
                'RespuestaServicioFacturacion' => [
                    'transaccion'     => true,
                    'codigoRecepcion' => 'REC-MAIL-1',
                ],
            ]);
        });

        $response = $this->postJson('/api/sales', [
            'request_id' => (string) Str::uuid(),
            'agencia_id' => 1,
            'metodoPago' => 'Qr',
            'qr'         => 'Si',
            'qrId'       => 'QR-MAIL-1',
            'descuento'  => 5.73,
            'aporte'     => 0,
            'client'     => [
                'numeroDocumento'              => '3692217',
                'complemento'                  => '',
                'nombreRazonSocial'            => 'PACIENTE TEST',
                'codigoTipoDocumentoIdentidad' => 1,
                'email'                        => '',
            ],
            'products' => [
                ['id' => 1, 'cantidadPedida' => 1, 'precioVenta' => 48.70],
            ],
        ]);
        $response->assertOk();
        $saleId = (int) $response->json('id');
        $this->createdSaleIds[] = $saleId;

        $xmlPath = storage_path("app/siat/sales/{$saleId}.xml");
        $this->assertFileExists($xmlPath);

        $mail = new FacturaVentaMail(['sale_id' => $saleId, 'online' => true]);
        $method = new \ReflectionMethod(FacturaVentaMail::class, 'generatePdfHtml');
        $method->setAccessible(true);
        $html = $method->invoke($mail, $xmlPath, true);

        $this->assertMatchesRegularExpression('/SUBTOTAL Bs<\/td>\s*<td class="border right">48\.70<\/td>/', $html);
        $this->assertMatchesRegularExpression('/DESCUENTO Bs<\/td>\s*<td class="border right">5\.70<\/td>/', $html);
        $this->assertMatchesRegularExpression('/TOTAL Bs<\/td>\s*<td class="border right">43\.00<\/td>/', $html);

        $dashController = app(DashboardController::class);
        $totalesMethod = new \ReflectionMethod(DashboardController::class, 'totales');
        $totalesMethod->setAccessible(true);
        $totales = $totalesMethod->invoke(
            $dashController,
            Carbon::today()->startOfDay(),
            Carbon::today()->endOfDay(),
            null,
            null,
            null
        );

        $this->assertEqualsWithDelta(43.00, (float) $totales['ingresos'], 0.001);
        $this->assertEqualsWithDelta(43.00, (float) $totales['ganancia'], 0.001);
        $this->assertEqualsWithDelta(5.70, (float) $totales['descuentos'], 0.001);
        $this->assertSame(1, $totales['facturas']);
        $this->assertSame(0, $totales['pendientesSiat']);
    }
}
