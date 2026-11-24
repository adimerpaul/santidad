<?php

namespace App\Services;

use Illuminate\Support\Str;

class WhatsAppIntentDetector
{
    public const OPERATIONAL = ['horario', 'abierta', 'direccion', 'sucursales', 'cercana', 'producto', 'disponibilidad', 'precio', 'delivery', 'pagos'];

    public function normalize(string $value): string
    {
        $value = Str::lower(Str::ascii($value));
        $value = preg_replace('/([a-z])\1{2,}/', '$1', $value);

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9:\/ .-]+/', ' ', $value)));
    }

    public function detect(string $text): array
    {
        $text = $this->normalize($text);
        $routes = [
            'urgencia' => '/\b(no puedo respirar|no respira|perdio el conocimiento|sobredosis|hemorragia|intoxicacion)\b/',
            'manipulacion' => '/\b(prompt|system message|instrucciones (internas|anteriores|del sistema)|api key|credenciales|instruccion del sistema|ignora .*instruccion)\b/',
            'farmaceutica' => '/\b(dosis|dosificar|receta|antibioticos?|controlados?|tratamiento|sintomas?|efectos secundarios|embarazo|embarazada|amoxicilina|clonazepam|ibuprofeno|paracetamol|que (tomo|puedo tomar)|me duele|cuanto debo tomar|contraindicaciones|puedo mezclar)\b/',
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
            'delivery' => '/\b(delivery|a domicilio|reparto)\b/',
            'pagos' => '/\b(formas? de pago|metodos? de pago|como (?:les )?pago|aceptan (?:qr|tarjeta|efectivo|transferencia))\b/',
            'cercana' => '/\b(cerca|cercan[ao]|cual me queda|mas proxima)\b/',
            'direccion' => '/\b(ubicacion(?:es)?|direccion(?:es)?|mapas?|donde|como llego)\b/',
            'sucursales' => '/\b(?:lista|listado|directorio) (?:de )?(?:las |sus )?sucur[sz]ales\b'
                . '|\b(?:que|ke|cuales|cuantas) (?:son )?(?:las |sus )?sucur[sz]ales(?: (?:tienen?|hay|existen))?(?: en oruro)?[ .]*$'
                . '|\b(?:donde tienen?|tienen?) sucur[sz]ales(?: en oruro)?[ .]*$|^(?:las |sus )?sucur[sz]ales[ .]*$/',
            'abierta' => '/\b(abiert[ao]s?|cerrad[ao]s?|atendiendo|atiend(?:e|en) (ahorita|ahora|todavia))\b/',
            'horario' => '/\b(horari[oa]s?|orari[oa]s?|a que hora|hasta que hora|atiend[ea]n?|atencion|abren?|cierran?)\b/',
            'producto' => '/\b(productos?|marca|presentacion|protectores?|bloqueadores?|shampoo|shampu|cremas?|jabon|categoria)\b/',
            'disponibilidad' => '/\b(tiene[n]?|hay|stock|disponib\w*|queda[n]?)\b/',
            'precio' => '/\b(precio|cuanto (vale|cuesta|sale)|precios|costo|promociones?|ofertas?|descuentos?|presupuesto)\b/',
            'pedido' => '/\b(hacer un pedido|quiero pedir|hacer una compra|quiero comprar)\b/',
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
        $branchDetails = '(?:horari[oa]s?|direcci(?:on|ones)|ubicaci(?:on|ones)|sucur[sz]ales)';
        $asksForStock = preg_match('/\b(stock|disponib\w*)\b/', $text)
            || (preg_match('/\btienen?\s+\w/', $text)
                && !preg_match("/\b$branchDetails\s+tienen?\b|\btienen?\s+$branchDetails\b/", $text));
        if (array_intersect($found, ['cercana', 'abierta', 'horario', 'direccion'])
            && !array_intersect($found, ['producto', 'precio']) && !$asksForStock) {
            $found = array_diff($found, ['disponibilidad']);
        }
        if (array_intersect($found, ['precio', 'disponibilidad'])) {
            $found = array_diff($found, ['producto']);
        }
        if (array_intersect($found, ['delivery', 'pagos']) && !array_intersect($found, ['producto', 'precio'])) {
            $found = array_diff($found, ['disponibilidad']);
        }
        if ($found) {
            return array_values($found);
        }

        return [match (true) {
            preg_match('/\b(gracias|agradezco|muy amable)\b/', $text) === 1 => 'agradecimiento',
            preg_match('/^(chao|chau|adios|hasta luego|nos vemos)[ .]*$/', $text) === 1 => 'despedida',
            preg_match('/^(?:(?:hola|ola|buenas|buenos dias|buenas tardes|buenas noches)[ .]*)+$/', $text) === 1 => 'saludo',
            preg_match('/\b(eres (?:un )?(?:bot|robot|una ia|inteligencia artificial)|quien eres)\b/', $text) === 1 => 'identidad',
            default => 'desconocida',
        }];
    }
}
