<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsAppProductCatalog
{
    private const GENERIC_SEARCH_WORDS = [
        'comp', 'comprimido', 'comprimidos', 'compuesto', 'compuestos',
        'caps', 'capsula', 'capsulas', 'blanda', 'blandas',
        'tableta', 'tabletas', 'tab', 'gragea', 'grageas',
        'jarabe', 'jarabes', 'jbe', 'gota', 'gotas', 'gts', 'gotero',
        'sobre', 'sobres', 'sachet', 'granulado', 'polvo',
        'suspension', 'susp', 'solucion', 'oral',
        'ampolla', 'ampollas', 'amp', 'inyectable', 'inyectables', 'vial', 'jeringa',
        'crema', 'cremas', 'pomada', 'pomadas', 'unguento', 'unguentos', 'gel',
        'spray', 'atomizador', 'nasal', 'supositorio', 'supositorios', 'ovulo', 'ovulos',
        'infantil', 'pediatrico', 'pediatrica', 'bebe', 'bebes', 'nino', 'ninos', 'kids', 'junior',
        'adulto', 'adultos', 'plus', 'forte', 'max', 'extra', 'ultra',
        'caja', 'frasco', 'fco', 'tubo', 'unidad', 'unidades', 'trat',
    ];

    public function __construct(private WhatsAppProductPolicy $policy, private WhatsAppIntentDetector $language,
        private PromotionPricingService $pricing)
    {
    }

    public function find(int $id): ?Product
    {
        $candidate = $this->policy->candidates()->find($id);

        return $candidate && $this->policy->allows($candidate) ? $candidate : null;
    }

    public function search(string $text): Collection
    {
        $terms = $this->terms($text);
        $wordTerms = array_values(array_filter(
            $terms,
            fn ($word) => strlen($word) >= 4 && !ctype_digit($word) && !preg_match('/^\d+(?:ml|g|gr|mg)$/', $word)
        ));
        if (!$wordTerms) {
            return collect();
        }

        $distinctiveTerms = array_values(array_filter(
            $wordTerms,
            fn ($word) => !in_array($word, self::GENERIC_SEARCH_WORDS, true)
        ));
        $sqlTerms = array_slice($distinctiveTerms ?: $wordTerms, 0, 4);

        $scores = [];
        $distinctiveCounts = [];
        $hasCat = Schema::hasTable('categories') && Schema::hasColumn('products', 'category_id');
        $hasSub = Schema::hasTable('subcategories') && Schema::hasColumn('products', 'subcategory_id');
        $query = $this->policy->candidates()->select('products.id', 'products.nombre', 'products.marca', 'products.nombreComun');
        if ($hasCat) {
            $query->leftJoin('categories', 'categories.id', '=', 'products.category_id')->addSelect('categories.name as catalog_category');
        }
        if ($hasSub) {
            $query->leftJoin('subcategories', 'subcategories.id', '=', 'products.subcategory_id')->addSelect('subcategories.name as catalog_subcategory');
        }
        $query->where(function ($query) use ($sqlTerms, $hasCat, $hasSub) {
            foreach ($sqlTerms as $word) {
                $prefix = substr($word, 0, strlen($word) >= 6 ? 4 : 3);
                foreach (['products.nombre', 'products.marca', 'products.nombreComun'] as $column) {
                    $query->orWhere($column, 'like', '%' . $prefix . '%');
                }
                if ($hasCat) {
                    $query->orWhere('categories.name', 'like', '%' . $prefix . '%');
                }
                if ($hasSub) {
                    $query->orWhere('subcategories.name', 'like', '%' . $prefix . '%');
                }
            }
        });

        $rankSql = [];
        $rankBindings = [];
        foreach ($sqlTerms as $word) {
            $prefix = substr($word, 0, strlen($word) >= 6 ? 4 : 3);
            $rankSql[] = '(CASE WHEN LOWER(products.nombre) LIKE ? THEN 3 WHEN LOWER(COALESCE(products.nombreComun, \'\')) LIKE ? THEN 2 ELSE 0 END)';
            $rankBindings[] = '%' . $prefix . '%';
            $rankBindings[] = '%' . $prefix . '%';
        }
        if ($rankSql) {
            $query->orderByRaw('(' . implode(' + ', $rankSql) . ') DESC', $rankBindings);
        }

        $normalizedQuery = $this->normalizePresentation($text);
        foreach ($query->orderBy('products.id')->limit(250)->get() as $candidate) {
            $candidateText = $this->normalizePresentation("$candidate->nombre $candidate->marca $candidate->nombreComun $candidate->catalog_category $candidate->catalog_subcategory");
            if (!$this->matchesRequestedFormText($normalizedQuery, $candidateText)) {
                continue;
            }
            $words = preg_split('/[^a-z0-9]+/', $candidateText);
            $score = 0;
            $strong = false;
            $distinctiveMatched = false;
            $distCount = 0;
            foreach ($terms as $term) {
                $isDistinctive = !ctype_digit($term)
                    && !preg_match('/^\d+(?:ml|g|gr|mg)$/', $term)
                    && !in_array($term, self::GENERIC_SEARCH_WORDS, true);
                $singular = strlen($term) >= 5 && str_ends_with($term, 's') ? rtrim($term, 's') : null;
                $plural = strlen($term) >= 4 && !str_ends_with($term, 's') ? ($term . 's') : null;
                if (in_array($term, $words, true)
                    || ($singular && in_array($singular, $words, true))
                    || ($plural && in_array($plural, $words, true))
                ) {
                    $score += $isDistinctive ? 5 : 3;
                    $strong = $strong || !ctype_digit($term);
                    if ($isDistinctive) {
                        $distinctiveMatched = true;
                        $distCount++;
                    }
                    continue;
                }
                if (preg_match('/^\d+(?:ml|g|gr|mg)?$/', $term)) {
                    if (!preg_match('/\b' . $term . '(?:ml|g|gr|mg)?\b/', $candidateText)) {
                        continue 2;
                    }
                    $score += 4;
                } elseif (strlen($term) >= 5 && array_filter($words, fn ($word) => $this->isTypoMatch($term, $word))) {
                    $score += $isDistinctive ? 4 : 2;
                    $strong = true;
                    if ($isDistinctive) {
                        $distinctiveMatched = true;
                        $distCount++;
                    }
                }
            }
            if ($distinctiveTerms && !$distinctiveMatched) {
                continue;
            }
            if ($strong && $score >= max(3, count($terms) * 2)) {
                $scores[$candidate->id] = $score;
                $distinctiveCounts[$candidate->id] = $distCount;
            }
        }
        if (count($distinctiveTerms) >= 2 && $distinctiveCounts) {
            $maxDist = max($distinctiveCounts);
            if ($maxDist >= 2) {
                foreach (array_keys($scores) as $candId) {
                    if (($distinctiveCounts[$candId] ?? 0) < $maxDist) {
                        unset($scores[$candId]);
                    }
                }
            }
        }
        arsort($scores);

        $ids = array_slice(array_keys($scores), 0, 15);
        $products = $this->policy->candidates()->whereIn('id', $ids)->get()->keyBy('id');
        return collect($ids)->map(fn ($id) => $products->get($id))->filter(fn ($product) => $product && $this->policy->allows($product))
            ->take(6)->values();
    }

    public function isReference(string $text): bool
    {
        return $this->terms($text) === [];
    }

    public function searchTerms(string $text): array
    {
        return $this->terms($text);
    }

    public function matchesRequestedFormAndGroup(string $customerText, Product $candidate): bool
    {
        $query = $this->normalizePresentation($customerText);
        $candidateText = $this->normalizePresentation("$candidate->nombre $candidate->marca $candidate->nombreComun");

        return $this->matchesRequestedFormText($query, $candidateText);
    }

    public function filterByRequestedForm(Collection $products, string $customerText): Collection
    {
        return $products->filter(fn (Product $p) => $this->matchesRequestedFormAndGroup($customerText, $p))->values();
    }

    private function matchesRequestedFormText(string $query, string $candidateText): bool
    {
        $rules = [
            '/\b(jarabes?|jbe)\b/' => '/\b(jarabes?|jbe|jar|suspension|susp|liq\w*|solucion\s+oral)\b/',
            '/\b(gotas?|gts|gotero)\b/' => '/\b(gotas?|gts|gotero|oftalm\w*|otic\w*)\b/',
            '/\b(sobres?|sachet|granulado)\b/' => '/\b(sobres?|sob|sachet|granul\w*|polvo)\b/',
            '/\b(suspension|susp)\b/' => '/\b(suspension|susp|jarabes?|jbe)\b/',
            '/\b(ampollas?|inyectables?|vial)\b/' => '/\b(amp\w*|iny\w*|vial|jeringa)\b/',
            '/\b(cremas?)\b/' => '/\b(crem\w*|topic\w*|derm\w*)\b/',
            '/\b(pomadas?|unguentos?)\b/' => '/\b(pomad\w*|pom|unguent\w*|ung)\b/',
            '/\b(gel)\b/' => '/\b(gel)\b/',
            '/\b(spray|atomizador)\b/' => '/\b(spray|atomiz\w*|nasal|neb\w*)\b/',
            '/\b(supositorios?|ovulos?)\b/' => '/\b(supos\w*|ovul\w*)\b/',
            '/\b(infantil|pediatric[oa]s?|bebes?|ninos?|kids|junior)\b/' => '/\b(infantil|inf|pediatr\w*|ped|bebes?|ninos?|kids|jr|junior)\b/',
        ];
        foreach ($rules as $askedPattern => $requiredCandidatePattern) {
            if (preg_match($askedPattern, $query) && !preg_match($requiredCandidatePattern, $candidateText)) {
                return false;
            }
        }

        return true;
    }

    public function relatedPresentations(Product $rejected, array $excludeIds = []): Collection
    {
        $genericTokens = ['trat', 'comp', 'comprimidos', 'caps', 'capsulas', 'tabletas', 'jarabe', 'gotas', 'crema', 'sobres', 'noche', 'adulto', 'infantil', 'forte', 'plus'];
        $nameWords = array_values(array_filter(
            preg_split('/[^a-z0-9]+/', $this->normalizePresentation((string) $rejected->nombre)),
            fn ($w) => strlen($w) >= 4 && !ctype_digit($w) && !preg_match('/^\d+(?:ml|mg|g)$/', $w) && !in_array($w, $genericTokens, true)
        ));
        if (!$nameWords) {
            return collect();
        }
        $rootWord = $nameWords[0];
        $exclude = array_unique(array_merge([(int) $rejected->id], array_map('intval', $excludeIds)));

        return $this->search($rootWord)
            ->reject(fn (Product $p) => in_array((int) $p->id, $exclude, true))
            ->filter(function (Product $p) use ($rootWord) {
                $candWords = preg_split('/[^a-z0-9]+/', $this->normalizePresentation((string) $p->nombre));
                return in_array($rootWord, $candWords, true);
            })
            ->take(6)
            ->values();
    }

    public function alternatives(Product $reference, ?Agencia $branch, bool $smaller): Collection
    {
        $name = preg_replace('/\b\d+\s*(?:ml|g|gr|mg)\b/i', '', $reference->nombre);
        $family = $this->language->normalize($name);
        $matches = $this->search($name)->where('id', '!=', $reference->id)->filter(function ($product) use ($family) {
            $base = preg_replace('/\b\d+\s*(?:ml|g|gr|mg)\b/i', '', $product->nombre);
            return $this->language->normalize($base) === $family;
        });
        if ($smaller) {
            if (!preg_match('/\b(\d+)\s*(ml|g|gr|mg)\b/i', $reference->nombre, $size)) {
                return collect();
            }
            return $matches->filter(fn ($product) => preg_match('/\b(\d+)\s*' . preg_quote($size[2], '/') . '\b/i', $product->nombre, $other)
                && (int) $other[1] < (int) $size[1])->values();
        }
        $referencePrice = $branch ? $this->priceValue($reference, $branch) : null;
        return $referencePrice === null ? collect() : $matches->filter(function ($product) use ($branch, $referencePrice) {
            $price = $this->priceValue($product, $branch);
            return $price !== null && $price < $referencePrice;
        })->values();
    }

    private function terms(string $text): array
    {
        $text = $this->normalizePresentation(mb_substr($text, 0, 240));
        $text = preg_replace('/\bshampu\b/', 'shampoo', $text);
        $text = preg_replace('/\b(?:bloqueador|protector) solar\b/', 'solar', $text);
        $text = preg_replace('/\b(promoci(?:on|ones)?|promos?|ofertas?|descuentos?|rebajas?|categoria|marca)\b/', '', $text);
        $terms = preg_split('/[^a-z0-9]+/', preg_replace('/\b(hola|ola|buenas?|buenos?|buen|dias?|tardes?|noches?|gracias|porfa|porfavor|disculp[ae]n?|perdon|senorita|senor|joven|amig[oa]s?|estimad[oa]s?|doctora?|farmaceutic[oa]|ustedes|me|te|se|le|nos|confirmas?|confirma(?:r)?|podrias?|puedes?|pueden|saber|decirme|dime|consulta(?:r)?|averigua(?:r)?|pregunta(?:r)?|pregunte|preguntaba|consulte|mencione|dije|dijiste|estabamos|viendo|buscando|anterior|anteriormente|antes|hace|rato|momento|tambien|entonces|ademas|igual|oye|oiga|mira|mire|che|pues|por|ahi|aqui|aca|alla|favor|tiene[ns]?|tendra[ns]?|hay|venden?|manejan?|trabajan?|cuentan|que|cual(?:es)?|cuanto|cuento|cuesta[ns]?|precio|precios|valor|del?|con|para|quedan?|quiero|quisiera|busco|necesito|producto|productos|medicamento|medicamentos|remedio|remedios|farmaco|farmacos|articulo|articulos|cosa|cosas|algo|disponibilidad|stock|en|los?|las?|una?|un|algun[oa]?s?|si|no|esta|estan|suc|agencias?|sucur[sz]al(?:es)?|farmacia|santidad|divina|oruro|otra|otro|esa|ese|este|mism[oa]|pedir|pedido|hacer|comprar|compra|vale[ns]?|salen?|costo|disponible[s]?|exacto|correcto|claro|dale|listo|ok|okay)\b/', ' ', $text));

        return array_slice(array_values(array_unique(array_filter($terms, fn ($word) => strlen($word) >= 3 || ctype_digit($word)))), 0, 12);
    }

    public function hasRestrictedMatch(string $text, bool $strictOnly = false): bool
    {
        $allTerms = $this->terms($text);
        $needles = array_slice(array_values(array_filter($allTerms, fn ($word) => strlen($word) >= 4 && !ctype_digit($word))), 0, 4);
        if (!$needles || !Schema::hasTable('products')) {
            return false;
        }
        $hasAuthorizedMatch = $this->search($text)->isNotEmpty();

        $candidates = Product::query()
            ->where(function ($query) use ($needles) {
                foreach ($needles as $word) {
                    $prefix = substr($word, 0, 4);
                    foreach (['nombre', 'marca', 'nombreComun'] as $column) {
                        $query->orWhere($column, 'like', '%' . $prefix . '%');
                    }
                }
            })
            ->limit(40)
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->policy->allows($candidate)) {
                continue;
            }
            // When an authorized product already matches or strictOnly is set, ignore unreviewed 'pending' products;
            // only flag genuinely controlled/prescription/restricted items.
            $strictlyRestricted = in_array($candidate->whatsapp_classification, ['controlled', 'prescription'], true)
                || $this->policy->isRestricted($candidate, true);
            if (($hasAuthorizedMatch || $strictOnly) && !$strictlyRestricted) {
                continue;
            }
            $candidateWords = preg_split('/[^a-z0-9]+/', $this->normalizePresentation("$candidate->nombre $candidate->marca $candidate->nombreComun"));
            $matched = 0;
            foreach ($allTerms as $term) {
                if (in_array($term, $candidateWords, true)
                    || (strlen($term) >= 5 && array_filter($candidateWords, fn ($w) => $this->isTypoMatch($term, $w)))) {
                    $matched++;
                }
            }
            if ($matched > 0 && $matched >= min(2, count($allTerms))) {
                return true;
            }
        }

        return false;
    }

    private function isTypoMatch(string $term, string $word): bool
    {
        $dist = levenshtein($term, $word);
        if ($dist === 1) {
            return true;
        }
        if ($dist === 2 && strlen($term) >= 8 && strlen($word) >= 8 && substr($term, 0, 3) === substr($word, 0, 3)) {
            return true;
        }
        $len = strlen($term);
        if ($len === strlen($word) && $len >= 5) {
            for ($i = 0; $i < $len - 1; $i++) {
                if ($term[$i] !== $word[$i]) {
                    $swapped = substr($term, 0, $i) . $term[$i + 1] . $term[$i] . substr($term, $i + 2);
                    return $swapped === $word;
                }
            }
        }

        return false;
    }

    private function normalizePresentation(string $text): string
    {
        $normalized = $this->language->normalize($text);
        $normalized = preg_replace('/\bcondon(?:es)?\b/', 'preservativos', $normalized);

        return preg_replace_callback('/\b(\d+)\s*(ml|mg|gr|g)\b/', fn ($part) => $part[1] . ($part[2] === 'gr' ? 'g' : $part[2]),
            $normalized);
    }

    public function availability(Product $product, Agencia $branch, int $quantity): ?bool
    {
        $column = 'cantidadSucursal' . $branch->id;
        $stock = Schema::hasColumn('products', $column) ? $product->getAttribute($column) : null;
        if ($stock === null && Schema::hasTable('inventario')) {
            $rows = DB::table('inventario')->where('product_id', $product->id)->where('agencia_id', $branch->id)->limit(2)->pluck('cantidad');
            $stock = $rows->count() === 1 ? $rows->first() : null;
        }

        return is_numeric($stock) ? (float) $stock >= max(1, $quantity) : null;
    }

    public function price(Product $product, Agencia $branch): ?string
    {
        $price = $this->priceValue($product, $branch);

        return $price !== null ? number_format($price, 2, ',', '.') : null;
    }

    public function priceValue(Product $product, Agencia $branch): ?float
    {
        if (config('services.whatsapp_webhook.catalog_price_channel') !== 'physical' || !is_numeric($product->precio) || $product->precio <= 0) {
            return null;
        }
        try {
            $price = $this->pricing->resolve($product, 'physical', $branch->id)['precio_venta'];
            return is_numeric($price) && $price > 0 ? (float) $price : null;
        } catch (\Illuminate\Database\QueryException) {
            return round((float) $product->precio, 2);
        }
    }

    public function promotion(Product $product, ?Agencia $branch = null): ?string
    {
        $details = $this->pricingDetails($product, $branch);

        return $details['promocion'] ?? null;
    }

    public function pricingDetails(Product $product, ?Agencia $branch = null): ?array
    {
        if (config('services.whatsapp_webhook.catalog_price_channel') !== 'physical' || !is_numeric($product->precio) || $product->precio <= 0) {
            return null;
        }
        try {
            $resolved = $this->pricing->resolve($product, 'physical', $branch?->id);
            $finalNum = is_numeric($resolved['precio_venta'] ?? null) && $resolved['precio_venta'] > 0
                ? (float) $resolved['precio_venta']
                : null;
            if ($finalNum === null) {
                return null;
            }
            $origNum = is_numeric($resolved['precio_original'] ?? null) && $resolved['precio_original'] > 0
                ? (float) $resolved['precio_original']
                : $finalNum;
            $pct = round((float) ($resolved['porcentaje'] ?? 0), 2);
            $hasDiscount = $pct > 0 && $origNum > $finalNum + 0.009;
            $promoName = !empty($resolved['promocion_etiqueta'])
                ? mb_substr((string) $resolved['promocion_etiqueta'], 0, 120)
                : (!empty($resolved['promocion_nombre']) ? mb_substr((string) $resolved['promocion_nombre'], 0, 120) : null);

            return [
                'precio_final_num' => $finalNum,
                'precio_final_bs' => number_format($finalNum, 2, ',', '.'),
                'precio_normal_num' => $origNum,
                'precio_normal_bs' => number_format($origNum, 2, ',', '.'),
                'tiene_descuento' => $hasDiscount,
                'porcentaje' => $hasDiscount ? $pct : 0.0,
                'promocion' => $hasDiscount ? $promoName : null,
            ];
        } catch (\Illuminate\Database\QueryException) {
            $base = round((float) $product->precio, 2);
            return [
                'precio_final_num' => $base,
                'precio_final_bs' => number_format($base, 2, ',', '.'),
                'precio_normal_num' => $base,
                'precio_normal_bs' => number_format($base, 2, ',', '.'),
                'tiene_descuento' => false,
                'porcentaje' => 0.0,
                'promocion' => null,
            ];
        }
    }

    public function imageFilename(Product $product): ?string
    {
        if (!$this->policy->allowsProductImage($product)) {
            return null;
        }
        $img = trim((string) ($product->imagen ?? ''));
        if ($img === '' || strcasecmp($img, 'productDefault.jpg') === 0) {
            return null;
        }

        return $img;
    }

    public function imageUrl(Product $product): ?string
    {
        $img = $this->imageFilename($product);
        if ($img === null) {
            return null;
        }
        if (preg_match('#^https?://#i', $img)) {
            return $img;
        }

        return is_file(public_path('images/' . $img))
            ? asset('images/' . rawurlencode($img))
            : null;
    }
}
