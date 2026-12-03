<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Product;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

class WhatsAppPromotions
{
    public function __construct(
        private WhatsAppProductPolicy $policy,
        private WhatsAppIntentDetector $language,
    ) {
    }

    public function active(?Agencia $branch = null, ?string $search = null): array
    {
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
        $items = [];

        if (Schema::hasTable('promotions')) {
            $relations = [];
            if (Schema::hasTable('categories')) {
                $relations[] = 'category:id,name';
            }
            if (Schema::hasTable('promotion_product') && Schema::hasTable('products')) {
                $relations[] = 'products';
            }
            if (Schema::hasTable('promotion_agencia') && Schema::hasTable('agencias')) {
                $relations[] = 'agencias:id,nombre';
            }

            $query = Promotion::query()
                ->when($relations, fn ($q) => $q->with($relations))
                ->where('activo', true)
                ->where(fn ($q) => $q->where('canal_fisico', true)->orWhere('canal_web', true)->orWhere('canal_app', true))
                ->where(fn ($q) => $q->whereNull('fecha_inicio')->orWhere('fecha_inicio', '<=', $now))
                ->where(fn ($q) => $q->where('permanente', true)->orWhereNull('fecha_fin')->orWhere('fecha_fin', '>=', $now));

            if ($branch && Schema::hasTable('promotion_agencia')) {
                $query->where(function ($q) use ($branch) {
                    $q->where('todas_agencias', true)
                        ->orWhereHas('agencias', fn ($aq) => $aq->where('agencias.id', $branch->id));
                });
            }

            $promotions = $query->orderByDesc('porcentaje')->orderByDesc('id')->limit(12)->get();
            foreach ($promotions as $promotion) {
                $categoryName = $promotion->relationLoaded('category') ? $promotion->category?->name : null;
                if ($categoryName && $this->isRestrictedCategory($categoryName)) {
                    continue;
                }

                $allowedProducts = collect();
                if ($promotion->alcance === 'PRODUCTOS') {
                    $loaded = $promotion->relationLoaded('products') ? $promotion->products : collect();
                    $allowedProducts = $loaded->filter(fn (Product $product) => $this->policy->allowsInPromotions($product))->values();
                    if ($allowedProducts->isEmpty()) {
                        continue;
                    }
                }

                $branchesLabel = $promotion->todas_agencias
                    ? 'Todas las sucursales'
                    : (($promotion->relationLoaded('agencias')
                        ? $promotion->agencias->map(fn (Agencia $a) => WhatsAppBranchDirectory::proseName($a))->implode(', ')
                        : '') ?: 'Sucursales seleccionadas');

                $items[] = [
                    'id' => (int) $promotion->id,
                    'nombre' => trim((string) $promotion->nombre),
                    'descripcion' => $promotion->descripcion ? trim((string) $promotion->descripcion) : null,
                    'porcentaje' => round((float) $promotion->porcentaje, 2),
                    'alcance' => $promotion->alcance,
                    'categoria' => $categoryName,
                    'productos' => $allowedProducts->take(4)->pluck('nombre')->values()->all(),
                    'cantidad_productos' => $allowedProducts->count(),
                    'sucursales' => $branchesLabel,
                    'permanente' => (bool) $promotion->permanente,
                    'vigencia' => ($promotion->permanente || !$promotion->fecha_fin)
                        ? 'Vigente'
                        : 'Hasta el ' . CarbonImmutable::parse($promotion->fecha_fin)->setTimezone(WhatsAppBranchDirectory::ZONE)->format('d/m/Y'),
                    'canales' => array_values(array_filter([
                        $promotion->canal_fisico ? 'sucursales' : null,
                        $promotion->canal_web ? 'web' : null,
                        $promotion->canal_app ? 'app' : null,
                    ])),
                ];
            }
        }

        if (!$items && Schema::hasTable('products') && Schema::hasColumn('products', 'porcentaje')) {
            $discounted = $this->policy->candidates()
                ->where('whatsapp_classification', 'non_regulated')
                ->where('porcentaje', '>', 0)
                ->orderByDesc('porcentaje')
                ->limit(6)
                ->get()
                ->filter(fn (Product $product) => $this->policy->allowsInPromotions($product));

            foreach ($discounted as $product) {
                $items[] = [
                    'id' => null,
                    'nombre' => $product->nombre,
                    'descripcion' => null,
                    'porcentaje' => round((float) $product->porcentaje, 2),
                    'alcance' => 'PRODUCTO_DIRECTO',
                    'categoria' => null,
                    'productos' => [$product->nombre],
                    'cantidad_productos' => 1,
                    'sucursales' => $branch ? WhatsAppBranchDirectory::proseName($branch) : 'Según disponibilidad en sucursal',
                    'permanente' => true,
                    'vigencia' => 'Vigente',
                    'canales' => ['sucursales'],
                ];
            }
        }

        if ($search !== null && trim($search) !== '' && $items) {
            $needle = $this->cleanSearch($search);
            if ($needle !== '') {
                $filtered = array_values(array_filter($items, function (array $item) use ($needle) {
                    $haystack = $this->language->normalize(implode(' ', [
                        $item['nombre'], $item['descripcion'] ?? '', $item['categoria'] ?? '', implode(' ', $item['productos']),
                    ]));
                    foreach (preg_split('/\s+/', $needle) as $word) {
                        if (strlen($word) >= 3 && str_contains($haystack, $word)) {
                            return true;
                        }
                    }
                    return false;
                }));
                if ($filtered) {
                    return array_slice($filtered, 0, 6);
                }
            }
        }

        return array_slice($items, 0, 6);
    }

    public function formatReply(?Agencia $branch = null, ?string $search = null): array
    {
        $promotions = $this->active($branch, $search);
        $branchLabel = $branch ? WhatsAppBranchDirectory::proseName($branch) : null;
        if (!$promotions) {
            $text = $branchLabel
                ? "Por el momento no tenemos promociones generales registradas para *{$branchLabel}* por este canal. Si buscas algún producto autorizado en particular, dime cuál es para confirmarte su disponibilidad y precio vigente."
                : 'Por el momento no tenemos promociones generales registradas por este canal. Si te interesa algún producto autorizado en particular, dime cuál es y en qué sucursal buscas para revisarte su disponibilidad y precio actual.';

            return ['text' => $text, 'promotions' => []];
        }

        $header = $branchLabel
            ? "Estas son las promociones vigentes para *{$branchLabel}*:"
            : 'Estas son nuestras promociones vigentes:';

        $lines = [$header];
        foreach ($promotions as $promo) {
            $pct = rtrim(rtrim(number_format((float) $promo['porcentaje'], 2, ',', '.'), '0'), ',');
            $scope = match ($promo['alcance']) {
                'TODAS_CATEGORIAS' => 'en catálogo general autorizado',
                'CATEGORIA' => $promo['categoria'] ? "en {$promo['categoria']}" : 'en categoría seleccionada',
                'PRODUCTOS' => $promo['productos'] ? 'en ' . implode(', ', $promo['productos']) : 'en productos seleccionados',
                default => '',
            };
            $detail = "• *{$promo['nombre']}*: {$pct}% de descuento" . ($scope ? " $scope" : '') . " ({$promo['sucursales']} · {$promo['vigencia']}).";
            $lines[] = $detail;
        }
        $lines[] = '¿Te gustaría consultar el precio o disponibilidad de algún producto en una sucursal?';

        return ['text' => implode("\n", $lines), 'promotions' => $promotions];
    }

    private function isRestrictedCategory(string $name): bool
    {
        return (bool) preg_match(
            '/\b(controlad[oa]s?|psicotropic[oa]s?|estupefacientes?|antibioticos?|receta)\b/',
            $this->language->normalize($name)
        );
    }

    private function cleanSearch(string $search): string
    {
        $normalized = $this->language->normalize($search);
        $cleaned = preg_replace(
            '/\b(que|cual(?:es)?|tiene[ns]?|hay|en|de|la|las|el|los|para|hoy|ahora|ahorita|vigentes?|activas?|promoci(?:on|ones)?|promos?|ofertas?|descuentos?|rebajas?|sucursal(?:es)?|farmacias?|santidad|divina)\b/',
            ' ',
            $normalized
        );

        return trim(preg_replace('/\s+/', ' ', (string) $cleaned));
    }
}
