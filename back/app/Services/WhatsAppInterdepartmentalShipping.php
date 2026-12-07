<?php

namespace App\Services;

use App\Models\SupportCase;

class WhatsAppInterdepartmentalShipping
{
    private const DESTINATIONS = [
        'cochabamba|cbba|cocha' => 'Cochabamba',
        'la paz' => 'La Paz',
        'el alto' => 'El Alto',
        'santa cruz(?: de la sierra)?|sta cruz|scz' => 'Santa Cruz',
        'chuquisaca' => 'Chuquisaca',
        'sucre' => 'Sucre',
        'potosi' => 'Potosí',
        'tarija' => 'Tarija',
        'beni' => 'Beni',
        'trinidad' => 'Trinidad',
        'pando' => 'Pando',
        'cobija' => 'Cobija',
    ];

    public function __construct(private WhatsAppIntentDetector $language, private WhatsAppProductCatalog $catalog)
    {
    }

    public function detect(string $message): ?array
    {
        $text = $this->language->normalize(mb_substr($message, 0, 500));
        $shipping = 'envio[s]?|enviar(?:me|lo|la)?|envia[nrs]?|encomienda[s]?|mandar(?:me|lo|la)?|delivery|entrega[s]?|entregan|despacho[s]?';
        if (!preg_match("/\b(?:$shipping)\b/", $text) || preg_match('/\b(?:cancela\w*|ya no quiero|no quiero|no necesito)\b/', $text)
            || array_intersect($this->language->detect($text), ['urgencia', 'farmaceutica', 'manipulacion'])) {
            return null;
        }

        $destination = null;
        foreach (self::DESTINATIONS as $aliases => $name) {
            if (preg_match("/\b(?:a|al|para|hasta|hacia|en|$shipping)\s+(?:(?:la |el )?(?:ciudad|departamento) del?\s+)?(?:el\s+)?(?:$aliases)\b(?!\s+(?:entre|esq(?:uina)?\b))/", $text)) {
                $destination = $name;
                break;
            }
        }
        if ($destination === null && !preg_match('/\b(fuera de oruro|otros? departamentos?|cualquier departamento|todo el pais|interdepartamental(?:es)?)\b/', $text)) {
            return null;
        }

        preg_match('/\b([1-9]\d{0,3}|una?|dos|tres|cuatro|cinco)\s*(?:u|unid(?:ades?)?|piezas?)\b/', $text, $quantity);
        $words = ['un' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5];
        return ['destination' => $destination, 'quantity' => isset($quantity[1]) ? ($words[$quantity[1]] ?? (int) $quantity[1]) : null];
    }

    public function request(SupportCase $case, string $message): ?array
    {
        $request = $this->detect($message);
        if ($request !== null) {
            return $request;
        }

        $text = $this->language->normalize($message);
        $pending = $case->whatsapp_context['pending_external_shipping'] ?? null;
        if (is_array($pending) && ($pending['until'] ?? 0) >= now()->timestamp
            && preg_match('/\b(?:previamente|ya consulte|me dijeron?|me dijo|si es posible|es posible|coordinar|encomienda|envio)\b/', $text)
            && !preg_match('/\b(?:cancela\w*|ya no|no quiero|no necesito)\b/', $text)
            && !array_intersect($this->language->detect($text), ['urgencia', 'farmaceutica', 'manipulacion'])) {
            return $pending;
        }
        return null;
    }

    public function plan(SupportCase $case, string $message): ?array
    {
        $request = $this->request($case, $message);
        if ($request === null) {
            return null;
        }
        $memory = $case->whatsapp_context_expires_at?->isPast() ? [] : ($case->whatsapp_context ?? []);
        $product = !empty($memory['product_id']) ? $this->catalog->find((int) $memory['product_id']) : null;
        $quantity = (int) ($request['quantity'] ?? $memory['quantity'] ?? 0);
        $target = $request['destination'] ? "a *{$request['destination']}*" : 'fuera de Oruro';
        $items = $quantity ? ($quantity === 1 ? '*1 unidad*' : "*{$quantity} unidades*") : null;
        $productRequest = $product ? ($items ? "$items de *{$product->nombre}*" : "*{$product->nombre}*") : $items;
        $opening = $productRequest ? "Entiendo que quieres {$productRequest} por encomienda {$target}."
            : "Entiendo que quieres coordinar una encomienda {$target}.";
        $reason = 'Encomienda ' . ($request['destination'] ? 'a ' . $request['destination'] : 'fuera de Oruro');
        if ($items) {
            $reason .= ' · ' . str_replace('*', '', $items);
        }
        if ($product) {
            $reason .= ' · ' . $product->nombre;
        }

        return [
            'reply' => [$opening . "\n\nVoy a pasar tu consulta al equipo para que confirme si es posible el envío y te indique el costo y el plazo.", null],
            'context' => ['external_shipping' => ['destination' => $request['destination'], 'quantity' => $quantity ?: null, 'product_id' => $product?->id]],
            'introduce' => false,
            'indicator' => 'human',
            'reason' => mb_substr($reason, 0, 100),
            'branch' => null,
        ];
    }
}
