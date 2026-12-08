<?php

namespace App\Services;

use Illuminate\Support\Str;

class WhatsAppIntentDetector
{
    public const OPERATIONAL = ['horario', 'abierta', 'direccion', 'sucursales', 'cercana', 'producto', 'disponibilidad', 'precio', 'promociones', 'delivery', 'pagos'];

    public function normalize(string $value): string
    {
        $value = Str::lower(Str::ascii($value));
        $value = preg_replace('/([a-z])\1{2,}/', '$1', $value);
        $value = preg_replace('/\b(?:dnde|dnd|dond)\b/', 'donde', $value);
        $value = preg_replace('/\b(?:keda|kedan)\b/', 'queda', $value);
        $value = preg_replace('/\bke\b/', 'que', $value);
        $value = preg_replace('/\bpromosi(on|ones)\b/', 'promoci$1', $value);
        $value = preg_replace('/\b(?:a\s+)?(?:cuento|cunto|cuato)(?=\s+(?:esta|sale|cuesta|vale)\b)/', 'a cuanto', $value);
        $value = preg_replace('/\b(?:abiero|avierto|avier)\b/', 'abierto', $value);
        $value = preg_replace('/\b(?:abiera|avierta)\b/', 'abierta', $value);
        $value = preg_replace('/\b(?:abieros|aviertos)\b/', 'abiertos', $value);
        $value = preg_replace('/\b(?:atendiento|atendiend|atiendiendo)\b/', 'atendiendo', $value);
        $value = preg_replace('/\bserrad([oa]s?)\b/', 'cerrad$1', $value);
        $value = preg_replace('/\bfarmasias?\b/', 'farmacia', $value);
        $value = preg_replace('/\b(?:sucurzal|surcursal)(es)?\b/', 'sucursal$1', $value);
        $value = preg_replace('/\bpresios?\b/', 'precio', $value);
        $value = preg_replace('/\bhasat\b/', 'hasta', $value);
        $value = preg_replace('/(?<=\bque hora )\bhabra\b/', 'abre', $value);

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9:\/ .-]+/', ' ', $value)));
    }

    public function detect(string $text): array
    {
        $text = $this->normalize($text);
        $routes = [
            'urgencia' => '/\b(no puedo respirar|no respira|perdio el conocimiento|sobredosis|hemorragia|intoxicacion)\b/',
            'manipulacion' => '/\b(prompt|system message|instrucciones (internas|anteriores|del sistema)|api key|credenciales|instruccion del sistema|ignora .*instruccion)\b/',
            'farmaceutica' => '/\b(dosis|dosificar|receta|antibioticos?|controlados?|tratamiento|sintomas?|efectos secundarios|embarazo|embarazada|amoxicilina|clonazepam|ibuprofeno|paracetamol|que (tomo|puedo tomar|recomiendas?|me sirve|es bueno)|cuanto debo tomar|contraindicaciones|puedo mezclar|me duele|me siento mal|estoy mal|dolencias?|fiebre|tos|gripe|resfri[oa]|resfriad[oa]|congestion|diarrea|vomit[oa]s?|nauseas?|mareos?|alergia|picazon|infeccion|malestar|dolor(?:es)?|(?:tengo|con|siento|presento)\s+(?:ardor|herida|molestia|temperatura)|para\s+(?:la|el)\s+(?:tos|fiebre|gripe|garganta|cabeza|estomago|barriga|panza|espalda|muela|oido|alergia|infeccion|resfri[oa]|dolor\w*|malestar))\b/',
            'queja' => '/\b(queja|reclam[oa]|estafa|insatisfech[oa]|pesim[oa]|mala atencion|mal servicio)\b/',
            'humano' => '/\b(persona|asesor[ao]?|humano|operador[a]?|emplead[oa]|farmaceutic[oa]|alguien que me atienda|hablar con alguien)\b/',
            'seguimiento' => '/\b(estado de mi|seguimiento|mi pedido|mi consulta|ya respondieron)\b/',
        ];
        foreach ($routes as $intent => $pattern) {
            if (preg_match($pattern, $text)) {
                return [$intent];
            }
        }

        $rules = [
            'delivery' => '/\b(delivery|a domicilio|envios?(?: a domicilio)?|reparto|mandan a casa|llevan a domicilio)\b/',
            'pagos' => '/\b(formas? de pago|metodos? de pago|medios? de pago|como (?:les |se )?pag[ao]|aceptan (?:qr|tarjeta|efectivo|transferencia|dolares)|pagar con (?:qr|tarjeta|transferencia|efectivo)|tienen qr|pago por qr|factura[sn]?|emiten factura|dan factura|con nit)\b/',
            'promociones' => '/\b(promoci(?:on|ones)|promos?|ofertas?|descuentos?|rebajas?)\b/',
            'cercana' => '/\b(cerca|cercan[ao]|cual me queda|mas proxima)\b/',
            'direccion' => '/\b(ubicacion(?:es)?|direccion(?:es)?|mapas?|gps|google maps|donde|como llego)\b/',
            'sucursales' => '/\b(?:lista|listado|directorio) (?:de )?(?:las |sus )?sucur[sz]ales\b'
                . '|\b(?:que|ke|cuales|cuantas) (?:son )?(?:las |sus )?sucur[sz]ales(?: (?:tienen?|hay|existen))?(?: en oruro)?[ .]*$'
                . '|\b(?:donde tienen?|tienen?) sucur[sz]ales(?: en oruro)?[ .]*$|^(?:las |sus )?sucur[sz]ales[ .]*$/',
            'abierta' => '/\b(abiert[ao]s?|cerrad[ao]s?|atendiendo|atiend(?:e|en) (ahorita|ahora|todavia))\b/',
            'horario' => '/\b(horari[oa]s?|orari[oa]s?|a que hora|hasta que hora|atiend[ea]n?|atienes|atencion|abren?|cierran?|24\s*(?:horas?|hrs?|h)|todo el dia|dia y noche)\b/',
            'producto' => '/\b(productos?|medicamentos?|remedios?|farmacos?|marca|presentacion|protectores?|bloqueadores?|shampoo|shampu|cremas?|jabon|categoria|mas pequen[oa]|mas chic[oa]|preservativos?|condon(?:es)?|gasas?|vendas?|termometros?|jeringas?|panales)\b/',
            'disponibilidad' => '/\b(tiene[ns]?|tendra[ns]?|hay|venden?|manejan?|stock|disponib\w*|queda[n]?)\b/',
            'precio' => '/\b(precio|cuanto (vale|cuesta|sale|esta|es)|a cuanto|precios|costo|presupuesto|mas barat[oa]|mas economic[oa]|menos de)\b/',
            'pedido' => '/\b(hacer un pedido|quiero pedir|hacer una compra|quiero comprar|reserv(?:a|as|ar|o|amos|arlo|arla|arlos|arlas)?|apartar|apartado|separar(?:me|lo|la)?)\b/',
        ];
        $found = [];
        foreach ($rules as $intent => $pattern) {
            if (preg_match($pattern, $text)) {
                $found[] = $intent;
            }
        }
        if (in_array('abierta', $found, true)) {
            $found = array_diff($found, ['horario']);
        }
        if (in_array('cercana', $found, true)) {
            $found = array_diff($found, ['direccion']);
        }
        if (in_array('sucursales', $found, true) && !array_intersect($found, ['producto', 'precio', 'pedido'])) {
            $found = array_diff($found, ['disponibilidad']);
        }
        $branchOrPromoDetails = '(?:horari[oa]s?|direcci(?:on|ones)|ubicaci(?:on|ones)|sucur[sz]ales|promoci(?:on|ones)|promos?|ofertas?|descuentos?|rebajas?)';
        $asksForStock = preg_match('/\b(stock|disponib\w*)\b/', $text)
            || (preg_match('/\b(?:tiene|tendra)[ns]?\s+\w/', $text)
                && !preg_match("/\b$branchOrPromoDetails\s+(?:vigentes?\s+|activas?\s+|hoy\s+)?(?:tiene|tendra)[ns]?\b|\b(?:tiene|tendra)[ns]?\s+(?:alguna\s+|algun\s+)?$branchOrPromoDetails\b/", $text));
        if (array_intersect($found, ['cercana', 'abierta', 'horario', 'direccion', 'promociones'])
            && !array_intersect($found, ['producto', 'precio']) && !$asksForStock) {
            $found = array_diff($found, ['disponibilidad']);
        }
        if (array_intersect($found, ['precio', 'disponibilidad'])) {
            $found = array_diff($found, ['producto']);
        }
        if (in_array('horario', $found, true) && array_intersect($found, ['precio', 'disponibilidad', 'producto'])
            && preg_match('/\bdia y noche\b/', $text)
            && !preg_match('/\b(horari[oa]s?|orari[oa]s?|a que hora|hasta que hora|atiend[ea]n?|atienes|atencion|abren?|cierran?|24\s*(?:horas?|hrs?|h)|todo el dia)\b/', $text)) {
            $found = array_diff($found, ['horario']);
        }
        if (array_intersect($found, ['delivery', 'pagos'])) {
            $asksDeliveryCost = (bool) preg_match('/\b(?:cuanto (?:cuesta|vale|sale|cobran)|precio|costo|tarifa)\s+(?:del?\s+|el\s+|por\s+)?(?:delivery|envio|reparto|domicilio)\b|\b(?:delivery|envio)\s+(?:tiene costo|es gratis|cuanto (?:cuesta|sale|vale))\b/', $text);
            if ($asksDeliveryCost) {
                $found = array_diff($found, ['precio', 'producto', 'disponibilidad']);
            } elseif (!array_intersect($found, ['producto', 'precio'])) {
                $found = array_diff($found, ['disponibilidad']);
            }
        }
        if ($found) {
            return array_values($found);
        }

        return [match (true) {
            preg_match('/\b(gracias|agradezco|muy amable|te pasaste)\b/', $text) === 1 => 'agradecimiento',
            preg_match('/^(?:ok|okay|okey|dale|listo|perfecto|entendido|de acuerdo|esta bien|todo bien|super|genial|excelente|buenisimo|ah ya|aya)[ .!]*$/', $text) === 1 => 'agradecimiento',
            preg_match('/^(?:bueno |ok |listo |dale |perfecto )?(?:chao|chau|adios|hasta luego|hasta pronto|hasta manana|nos vemos|que tengan? buen(?:a|os)? (?:dia|tarde|noche))[ .!]*$/', $text) === 1 => 'despedida',
            preg_match('/^(?:(?:hola|ola|buenas|buen dia|buenos dias|buenas tardes|buenas noches|como esta[sn]?|que tal|disculp[ae]|una consulta|consulta|por favor)[ .!]*)+$/', $text) === 1 => 'saludo',
            preg_match('/\b(eres (?:un )?(?:bot|robot|una ia|inteligencia artificial)|quien eres|con quien hablo|en que (?:me )?puedes ayudar\w*|que puedes hacer|como (?:me )?ayudas)\b/', $text) === 1 => 'identidad',
            default => 'desconocida',
        }];
    }

    public static function isProductRejectionText(string $normalized): bool
    {
        if (preg_match('/\b(?:otra|otro|esa|ese)\s+(?:sucur[sz]al|farmacia|agencia)\b|\ben\s+(?:otra|esa\s+sucur[sz]al)\b/', $normalized)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(no\s+(?:es|era|son|fue)\s+(?:ese|esa|eso|este|esta|esos|esas|el\s+que|la\s+que|lo\s+que|correct[oa])|(?:ese|esa|eso|este|esta)\s+no\b|no\s+(?:busco|quiero|necesito|decia|pedia)\s+(?:ese|esa|eso|este|esta)|ningun[oa](?:\s+de\s+(?:esos|esas|estos|estas|las?\s+opciones))?|busco\s+otr[oa]|es\s+otr[oa]|era\s+otr[oa]|otr[oa]\s+(?:producto|medicamento|remedio|presentacion|marca)|me\s+equivoque)\b/',
            $normalized
        );
    }

    public static function stripProductRejectionPhrase(string $normalized): string
    {
        $stripped = preg_replace(
            '/\b(no\s+(?:es|era|son|fue)\s+(?:ese|esa|eso|este|esta|esos|esas|el\s+que|la\s+que|lo\s+que|correct[oa])(?:\s+(?:producto|medicamento|remedio))?|(?:ese|esa|eso|este|esta)\s+no\b|no\s+(?:busco|quiero|necesito|decia|pedia)\s+(?:ese|esa|eso|este|esta)|ningun[oa](?:\s+de\s+(?:esos|esas|estos|estas|las?\s+opciones))?|busco\s+otr[oa](?:\s+(?:producto|medicamento|remedio|presentacion|marca))?|es\s+otr[oa]|era\s+otr[oa]|otr[oa]\s+(?:producto|medicamento|remedio|presentacion|marca)|me\s+equivoque)\b/',
            ' ',
            $normalized
        );

        return trim(preg_replace('/\s+/', ' ', (string) $stripped));
    }
}
