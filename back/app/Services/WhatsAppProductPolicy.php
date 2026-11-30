<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class WhatsAppProductPolicy
{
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

    public function isRestricted(Product $product, bool $allowRegisteredOtc = false): bool
    {
        $this->subcategoryNames ??= DB::table('subcategories')->pluck('name', 'id')->all();
        $name = $this->subcategoryNames[$product->subcategory_id] ?? '';
        $registroPattern = $allowRegisteredOtc
            ? '/^\s*(?:DI|RSL)(?:[\s-]*\d)/i'
            : '/^\s*(?:II|NN|DI|RSL)(?:[\s-]*\d)/i';

        return (bool) preg_match('/\b(controlad[oa]s?|psicotropic[oa]s?|estupefacientes?|antibioticos?|receta|dispositivos? medicos?|reactivos? de diagnostico)\b/', $this->language->normalize((string) $name))
            || (bool) preg_match($registroPattern, (string) $product->registroSanitario)
            || (!$allowRegisteredOtc && $this->language->detect((string) $product->nombre)[0] === 'farmaceutica');
    }
}
