<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\PromotionPricingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class TiendaController extends Controller
{
    public function __construct(private readonly PromotionPricingService $promotionPricing)
    {
    }

    function sucursales(){
        return \App\Services\WhatsAppBranchDirectory::sortBranches(
            \App\Models\Agencia::where('status', 'ACTIVO')->get()
        )->map(fn (\App\Models\Agencia $agencia) => \App\Services\TiendaWebService::presentPublicAgencia($agencia));
    }

    public function productos(Request $request)
    {
        $search   = trim((string) $request->get('search', ''));
        $paginate = (int) ($request->get('per_page') ?? 12 * 5);
        $agenciaId = (int) $request->get('agencia_id', 0);
        $categoryId = (int) $request->get('category_id', 0);
        $subcategoryId = (int) $request->get('subcategory_id', 0);
        $ofertas = $request->boolean('ofertas');
        // Solo productos con stock en esa sucursal (columna cantidadSucursal{id})
        $disponibleEn = (int) $request->get('disponible_en', 0);
        $colDisponible = $disponibleEn > 0 && Schema::hasColumn('products', 'cantidadSucursal' . $disponibleEn)
            ? 'cantidadSucursal' . $disponibleEn
            : null;
        $orden = (string) $request->get('orden', '');
        $scopeOfertas = $ofertas
            ? $this->promotionPricing->activeScopeIds('web', $agenciaId ?: null)
            : ['product_ids' => [], 'category_ids' => []];
        $offerOrderClauses = ($ofertas && !in_array($orden, ['menor', 'mayor'], true))
            ? $this->buildOfferOrderClauses($agenciaId ?: null)
            : [];

        $productos = Product::query()
            // 🔧 tolerante: ACTIVO como texto y 1/true por si quedara histórico
            ->where(function ($q) {
                $q->where('activo', 'ACTIVO')
                  ->orWhere('activo', 1)
                  ->orWhere('activo', '1')
                  ->orWhere('activo', true)
                  ->orWhereIn('activo', ['true', 'TRUE']);
            })
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where(function ($qq) use ($like) {
                    $qq->where('nombre', 'like', $like)
                       ->orWhere('descripcion', 'like', $like)
                       ->orWhere('composicion', 'like', $like);
                });
            })
            ->when($categoryId > 0, fn ($q) => $q->where('category_id', $categoryId))
            ->when($subcategoryId > 0, fn ($q) => $q->where('subcategory_id', $subcategoryId))
            ->when($ofertas, function ($q) use ($scopeOfertas) {
                $q->where(function ($ofertasQuery) use ($scopeOfertas) {
                    $ofertasQuery->where('en_oferta', 1);

                    if (!empty($scopeOfertas['all_categories']) || !empty($scopeOfertas['product_ids']) || !empty($scopeOfertas['category_ids'])) {
                        $ofertasQuery->orWhere(function ($promotionQuery) use ($scopeOfertas) {
                            $promotionQuery->where(function ($scopeQuery) use ($scopeOfertas) {
                                if (!empty($scopeOfertas['all_categories'])) {
                                    $scopeQuery->whereRaw('1 = 1');
                                    return;
                                }
                                if (!empty($scopeOfertas['product_ids'])) {
                                    $scopeQuery->whereIn('id', $scopeOfertas['product_ids']);
                                }
                                if (!empty($scopeOfertas['category_ids'])) {
                                    $method = !empty($scopeOfertas['product_ids']) ? 'orWhereIn' : 'whereIn';
                                    $scopeQuery->{$method}('category_id', $scopeOfertas['category_ids']);
                                }
                            });

                            if (!empty($scopeOfertas['excluded_subcategory_ids'])) {
                                $promotionQuery->where(function ($allowedQuery) use ($scopeOfertas) {
                                    $allowedQuery->whereNull('subcategory_id')
                                        ->orWhereNotIn('subcategory_id', $scopeOfertas['excluded_subcategory_ids']);
                                });
                            }
                        });
                    }
                });
            })
            ->when($colDisponible, fn ($q) => $q->where($colDisponible, '>', 0))
            ->when(!empty($offerOrderClauses), function ($q) use ($offerOrderClauses) {
                foreach ($offerOrderClauses as $clause) {
                    $q->orderByRaw($clause);
                }
            })
            ->when(empty($offerOrderClauses), function ($q) use ($orden) {
                $q->when($orden === 'menor', fn ($qq) => $qq->orderBy('precio'))
                  ->when($orden === 'mayor', fn ($qq) => $qq->orderByDesc('precio'))
                  ->when($orden === 'descuento', fn ($qq) => $qq->orderByDesc('porcentaje'))
                  ->orderBy('en_oferta', 'desc')
                  ->orderByDesc('id');
            })
            ->paginate($paginate);

        $productos->getCollection()->transform(function ($product) use ($agenciaId) {
            $img = $product->imagen ?? '';
            $isAbsolute = is_string($img) && preg_match('#^https?://#i', $img);
            if (!$isAbsolute) {
                if (empty($img) || !file_exists(public_path('images/' . $img))) {
                    $product->imagen = 'productDefault.jpg';
                }
            }
            $esOfertaManual = (bool) $product->en_oferta;
            $product->setAttribute('en_oferta_manual', $esOfertaManual);
            $pricing = $this->promotionPricing->resolve($product, 'web', $agenciaId ?: null);
            $product->en_oferta = $esOfertaManual || $pricing['mostrar_en_ofertas'];
            $product->setAttribute('precioVenta', $pricing['precio_venta']);
            $product->setAttribute('porcentajeEfectivo', $pricing['porcentaje']);
            $product->setAttribute('promocionId', $pricing['promocion_id']);
            $product->setAttribute('promocion', $pricing['promocion_nombre']);
            // Gracias al accessor en el modelo, activo ya viene como 'ACTIVO'/'INACTIVO'
            return $product;
        });

        return $productos;
    }

    public function productosId(Request $request, $id)
    {
        $producto = Product::find($id);
        if (!$producto) {
            return response()->json(['message' => 'Producto no encontrado tienda controller'], 404);
        }

        $img = $producto->imagen ?? '';
        $isAbsolute = is_string($img) && preg_match('#^https?://#i', $img);

        if (!$isAbsolute) {
            if (empty($img) || !file_exists(public_path('images/' . $img))) {
                $producto->imagen = 'productDefault.jpg';
            }
        }

        $agenciaId = (int) $request->get('agencia_id', 0);
        $pricing = $this->promotionPricing->resolve($producto, 'web', $agenciaId ?: null);
        $producto->en_oferta = (bool) $producto->en_oferta || $pricing['mostrar_en_ofertas'];
        $producto->setAttribute('precioVenta', $pricing['precio_venta']);
        $producto->setAttribute('porcentajeEfectivo', $pricing['porcentaje']);
        $producto->setAttribute('promocionId', $pricing['promocion_id']);
        $producto->setAttribute('promocion', $pricing['promocion_nombre']);

        return response()->json($producto);
    }

    private function buildOfferOrderClauses(?int $agenciaId): array
    {
        $clauses = [
            // 1ra prioridad: productos marcados manualmente con "Poner en oferta" (en_oferta = 1)
            'CASE WHEN COALESCE(en_oferta, 0) != 0 THEN 1 ELSE 0 END DESC',
        ];

        // 2do criterio: productos con stock disponible antes que agotados
        $stockCols = array_values(array_filter(
            Schema::getColumnListing('products'),
            fn (string $col) => (bool) preg_match('/^cantidadSucursal\d+$/', $col)
        ));
        if ($stockCols) {
            $sumSql = implode(' + ', array_map(fn (string $c) => "COALESCE({$c}, 0)", $stockCols));
            $clauses[] = "CASE WHEN ({$sumSql}) > 0 THEN 1 ELSE 0 END DESC";
        }

        // 3er criterio: encabezan los productos más vendidos (desde caché de 2 horas, 0 joins)
        $ranking = app(\App\Services\TiendaWebService::class)->rankingMasVendidos();
        if (!empty($ranking)) {
            $topIds = array_values(array_unique(array_map('intval', array_keys($ranking))));
            $clauses[] = 'CASE WHEN id IN (' . implode(',', $topIds) . ') THEN 1 ELSE 0 END DESC';
        }

        // 4to criterio: de mayor % de descuento efectivo real al menor (incluyendo promociones web activas)
        $clauses[] = $this->buildEffectiveDiscountSql($agenciaId) . ' DESC';

        // 5to criterio: desempate por volumen de unidades vendidas entre los más vendidos
        if (!empty($ranking)) {
            $whenParts = [];
            foreach (array_slice($ranking, 0, 150, true) as $pid => $qty) {
                $idInt = (int) $pid;
                $qtyNum = round((float) $qty, 2);
                if ($idInt > 0 && $qtyNum > 0) {
                    $whenParts[] = "WHEN {$idInt} THEN {$qtyNum}";
                }
            }
            if ($whenParts) {
                $clauses[] = 'CASE id ' . implode(' ', $whenParts) . ' ELSE 0 END DESC';
            }
        }

        $clauses[] = 'id DESC';

        return $clauses;
    }

    private function buildEffectiveDiscountSql(?int $agenciaId): string
    {
        $meta = $this->promotionPricing->activeDiscountRules('web', $agenciaId);
        $rules = $meta['rules'] ?? [];
        $excludedSubIds = array_values(array_unique(array_map('intval', $meta['excluded_subcategory_ids'] ?? [])));
        $expr = 'COALESCE(porcentaje, 0)';

        foreach ($rules as $rule) {
            $pct = round((float) ($rule['porcentaje'] ?? 0), 2);
            if ($pct <= 0) {
                continue;
            }
            $alcance = $rule['alcance'] ?? '';
            $cond = null;
            if ($alcance === 'TODAS_CATEGORIAS') {
                $cond = '1 = 1';
            } elseif ($alcance === 'CATEGORIA' && !empty($rule['category_id'])) {
                $cond = 'category_id = ' . (int) $rule['category_id'];
            } elseif ($alcance === 'PRODUCTOS' && !empty($rule['product_ids'])) {
                $ids = array_values(array_unique(array_map('intval', $rule['product_ids'])));
                $cond = 'id IN (' . implode(',', $ids) . ')';
            }
            if ($cond === null) {
                continue;
            }
            if ($excludedSubIds) {
                $cond .= ' AND (subcategory_id IS NULL OR subcategory_id NOT IN (' . implode(',', $excludedSubIds) . '))';
            }
            $expr = "CASE WHEN ({$cond}) AND {$pct} > ({$expr}) THEN {$pct} ELSE ({$expr}) END";
        }

        return $expr;
    }
}
