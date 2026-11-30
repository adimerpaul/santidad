<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class WhatsAppProductPolicy
{
    private ?array $categoryNames = null;
    private ?array $subcategoryNames = null;
    public const CLASSIFICATIONS = ['non_regulated', 'otc', 'prescription', 'controlled', 'pending'];
    // OTC (venta libre verificada) solo expone precio, disponibilidad y sucursal; nunca usos, dosis ni recomendaciones.
    public const CATALOG_CLASSIFICATIONS = ['non_regulated', 'otc'];

    public function __construct(private WhatsAppIntentDetector $language)
    {
    }

    public function candidates(): Builder
    {
        return Product::whereIn('whatsapp_classification', self::CATALOG_CLASSIFICATIONS)->whereIn('activo', ['ACTIVO', '1', 'TRUE', 'true', 'ON', 'YES']);
    }

    public function allows(Product $product): bool
    {
        return in_array($product->whatsapp_classification, self::CATALOG_CLASSIFICATIONS, true)
            && $product->activo === 'ACTIVO'
            && !$this->isRestricted($product, $this->isOtc($product));
    }

    public function isOtc(Product $product): bool
    {
        return $product->whatsapp_classification === 'otc';
    }

    public function allowsInPromotions(Product $product): bool
    {
        return $this->allows($product) && !$this->isOtc($product);
    }

    public function allowsProductImage(Product $product): bool
    {
        $catName = '';
        if (!empty($product->category_id)) {
            $this->categoryNames ??= \Illuminate\Support\Facades\Schema::hasTable('categories')
                ? DB::table('categories')->pluck('name', 'id')->all()
                : [];
            $catName = (string) ($this->categoryNames[$product->category_id] ?? '');
        }
        $subName = '';
        if (!empty($product->subcategory_id)) {
            $this->subcategoryNames ??= \Illuminate\Support\Facades\Schema::hasTable('subcategories')
                ? DB::table('subcategories')->pluck('name', 'id')->all()
                : [];
            $subName = (string) ($this->subcategoryNames[$product->subcategory_id] ?? '');
        }

        $taxonomy = $this->language->normalize("$catName $subName");
        if ($taxonomy !== '' && preg_match('/\b(salud\s+sexual|sexual\w*|preservativ\w*|condon\w*|lubricant\w*|intim[oa]s?|planificacion\s+familiar)\b/', $taxonomy)) {
            return false;
        }

        $prodName = $this->language->normalize((string) $product->nombre);
        if ($prodName !== '' && preg_match('/\b(preservativ\w*|condon\w*|kama\s*sutra|masculan|man\s*dingo|sildenafil\w*|tadalafil\w*|vigorizant\w*|retardant\w*)\b/', $prodName)) {
            return false;
        }

        return true;
    }

    public function isRestricted(Product $product, bool $allowRegisteredOtc = false): bool
    {
        $this->subcategoryNames ??= \Illuminate\Support\Facades\Schema::hasTable('subcategories')
            ? DB::table('subcategories')->pluck('name', 'id')->all()
            : [];
        $name = $this->subcategoryNames[$product->subcategory_id] ?? '';
        $normalizedSub = $this->language->normalize((string) $name);
        $subPattern = $allowRegisteredOtc
            ? '/\b(controlad[oa]s?|psicotropic[oa]s?|estupefacientes?|antibioticos?|receta|reactivos? de diagnostico)\b/'
            : '/\b(controlad[oa]s?|psicotropic[oa]s?|estupefacientes?|antibioticos?|receta|dispositivos? medicos?|reactivos? de diagnostico)\b/';
        $registroPattern = $allowRegisteredOtc
            ? '/^\s*RSL(?:[\s-]*\d)/i'
            : '/^\s*(?:II|NN|DI|RSL)(?:[\s-]*\d)/i';

        return (bool) preg_match($subPattern, $normalizedSub)
            || (bool) preg_match($registroPattern, (string) $product->registroSanitario)
            || (!$allowRegisteredOtc && $this->language->detect((string) $product->nombre)[0] === 'farmaceutica');
    }
}
