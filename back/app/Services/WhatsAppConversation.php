<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Product;
use App\Models\SupportCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

class WhatsAppConversation
{
    private const BRANCH_INTENTS = ['horario', 'abierta', 'direccion', 'sucursales', 'cercana'];
    private const PRODUCT_INTENTS = ['producto', 'disponibilidad', 'precio', 'pedido'];
    private const HANDOFFS = [
        'humano' => 'Solicitó atención humana',
        'queja' => 'Queja o reclamo',
        'seguimiento' => 'Seguimiento de una consulta',
        'urgencia' => 'Posible urgencia de salud',
        'farmaceutica' => 'Solicitó orientación farmacéutica',
        'manipulacion' => 'Mensaje fuera del alcance del asistente',
    ];

    public function __construct(private WhatsAppIntentDetector $language, private WhatsAppBranchDirectory $directory,
        private WhatsAppProductCatalog $catalog, private AIIntentService $ai, private WhatsAppAiExamples $examples)
    {
    }

    public function plan(SupportCase $case, string $message, ?string $choice, ?array $location = null, bool $allowAi = true): ?array
    {
        $text = $this->language->normalize(mb_substr($message, 0, 500));
        $intents = $this->language->detect($text);
        $learned = $intents === ['desconocida'] ? $this->examples->lookup($text) : null;
        if ($learned) {
            $intents = [$learned];
        }
        $resolve = fn (?array $topics = null) => $this->resolve($case, $message, $choice, $location, $topics ?? ($learned ? [$learned] : null));
        if (!$allowAi || !$this->ai->enabled() || $choice !== null || $location !== null
            || isset(self::HANDOFFS[$intents[0]]) || in_array($text, ['0', 'menu'], true) || ctype_digit($text)) {
            return $resolve();
        }

        preg_match_all('/\b(horarios?|sucursales?|atienden?|abiert[ao]s?|cerrad[ao]s?|hora|ubicacion|direccion|cerca|hoy|manana|domingo|feriado|otra|ahi|precio|producto|stock|pasar|puedo|ir|hola|gracias|adios|cuesta)\b/', $text, $words);
        $context = $case->whatsapp_context_expires_at?->isFuture() ? ($case->whatsapp_context ?? []) : [];
        try {
            $result = $this->ai->decide($case->id, implode(' ', array_slice(array_unique($words[0]), 0, 20)), $intents, [
                'temas_anteriores' => array_values(array_intersect($context['intents'] ?? [], WhatsAppIntentDetector::OPERATIONAL)),
                'sucursal_identificada' => !empty($context['branch_id']),
                'producto_identificado' => !empty($context['product_id']),
            ], $resolve);
            if ($result !== null) {
                return $result;
            }
        } catch (Throwable $ignored) {
            // Un fallo de IA no interrumpe la respuesta local.
        }

        return $resolve();
    }

    private function resolve(SupportCase $case, string $message, ?string $choice, ?array $location, ?array $topics): ?array
    {
        $step = $case->whatsapp_bot_step;
        $expired = $case->whatsapp_context_expires_at?->isPast();
        $memory = !$expired ? ($case->whatsapp_context ?? []) : [];
        if ($expired && in_array($step, ['branch', 'product', 'order'], true)) {
            $step = 'conversation';
        }
        $text = $this->language->normalize(mb_substr($message, 0, 500));
        $intents = $this->language->detect($text);
        $intent = $intents[0];
        if (in_array($text, ['0', 'menu'], true)) {
            return null;
        }
        if ($intent === 'identidad') {
            return $this->result('Soy el asistente virtual de Farmacias Santidad Divina.', $memory) + ['introduce' => false];
        }
        if ($intent === 'saludo') {
            return $this->result("Hola, soy el asistente de Farmacias Santidad Divina.\n\n¿En qué podemos ayudarte?", $memory)
                + ['introduce' => false];
        }
        if ($intent === 'agradecimiento' || $intent === 'despedida') {
            return $this->result($intent === 'agradecimiento' ? '¡Con gusto!' : '¡Hasta luego!', $memory);
        }

        $branches = $this->directory->active();
        $matches = $this->directory->match($text, $branches);
        $exact = $this->directory->match($text, $matches, false);
        $explicitBranch = $matches->count() === 1 ? (int) $matches->first()->id : null;
        $branchConfirmed = $exact->count() === 1;
        if (isset(self::HANDOFFS[$intent]) || $choice === 'support:menu:4' || ($step === 'menu' && $text === '4')) {
            $intent = isset(self::HANDOFFS[$intent]) ? $intent : 'humano';
            if (!$branchConfirmed && ($matches->isNotEmpty() || preg_match('/\b(otra|otro)\b/', $text))) {
                unset($memory['branch_confirmed']);
            }
            return $this->handoff($memory, self::HANDOFFS[$intent], $branchConfirmed ? $explicitBranch : null,
                match ($intent) {
                    'urgencia' => 'Si hay peligro inmediato, busca atención de emergencia ahora. Tu consulta quedó pendiente para el equipo.',
                    'farmaceutica' => 'Para orientación farmacéutica, consulta a un profesional autorizado. Tu consulta quedó pendiente para que el equipo pueda orientarte sobre el canal adecuado.',
                    default => null,
                });
        }

        if (preg_match('/^support:menu:[1-3]$/', $choice ?? '') || ($step === 'menu' && !$memory && preg_match('/^[1-3]$/', $text))) {
            return null;
        }
        if (preg_match('/^support:branch:([1-9][0-9]{0,17})$/', $choice ?? '', $parts)
            || ($step === 'branch' && preg_match('/^([1-9][0-9]{0,17})$/', $text, $parts))) {
            $explicitBranch = $branches->contains('id', (int) $parts[1]) ? (int) $parts[1] : null;
            $branchConfirmed = $explicitBranch !== null;
            $intents = $memory['intents'] ?? ['horario', 'direccion'];
            $matches = collect();
        } elseif ($location !== null) {
            $nearest = $this->directory->nearest($branches, $location[0], $location[1]);
            $explicitBranch = $nearest ? (int) $nearest->id : null;
            $intents = ['cercana'];
            $matches = collect();
            if (!$nearest) {
                return $this->result('Por ahora no tengo ubicaciones confirmadas para comparar. ¿Qué sucursal deseas consultar?', $memory, 'waiting');
            }
        }

        $branchId = $explicitBranch ?? ($memory['branch_id'] ?? null);
        $asksForAnotherBranch = $explicitBranch === null && preg_match('/\b(otra|otro)\b/', $text);
        if ($asksForAnotherBranch) {
            $branchId = null;
            $memory['pending'] = 'branch';
        }
        if ($matches->count() > 1) {
            $branchId = null;
        }
        $branch = $branches->firstWhere('id', $branchId);
        $previous = $memory['intents'] ?? match ($step) {
            'product' => ['producto'], 'order' => ['pedido'], 'branch' => ['horario', 'direccion'], default => [],
        };
        [$date, $time, $timeQuestion, $ambiguousTime] = $this->directory->when($text) + [3 => null];
        if (isset($memory['ambiguous_time']) && preg_match('/^(a[ .]*m[ .]*|p[ .]*m[ .]*|de la manana|de la tarde|de la noche)$/', $text)) {
            [$date, $time, $timeQuestion] = $this->directory->when('a las ' . $memory['ambiguous_time'] . ' ' . $text);
        }
        $followsContext = $intent === 'desconocida' && ($explicitBranch !== null || $date !== null || $time !== null || $timeQuestion
            || !empty($memory['pending']) || preg_match('/\b(esa|ese|otra|otro|ahi|el de)\b/', $text));
        if (($followsContext || in_array($step, ['product', 'order'], true)) && $previous && $intents === ['desconocida']) {
            $intents = $previous;
        }
        if ($intents === ['desconocida'] && $explicitBranch !== null) {
            $intents = ['horario', 'direccion'];
        }

        if ($intents === ['desconocida'] && $topics) {
            if (in_array('humano', $topics, true)) {
                return $this->handoff($memory, 'La consulta requiere atención humana', null);
            }
            $operational = array_values(array_intersect($topics, WhatsAppIntentDetector::OPERATIONAL));
            if ($operational) {
                $intents = $operational;
            }
        }

        $indicator = 'automatic';
        if ($intents === ['desconocida']) {
            $memory['unknown'] = ($memory['unknown'] ?? 0) + 1;
            return $memory['unknown'] >= 2
                ? $this->handoff($memory, 'El asistente no pudo comprender la consulta', $explicitBranch)
                : $this->result('¿Puedes contarme un poco más? Puedo ayudarte con horarios, direcciones o consultas de productos. También puedes pedir hablar con una persona.', $memory, $indicator === 'automatic' ? 'waiting' : $indicator);
        }

        $branchesRequested = array_intersect($intents, self::BRANCH_INTENTS);
        $productsRequested = array_intersect($intents, self::PRODUCT_INTENTS);
        $refersToPreviousBranch = !$asksForAnotherBranch && ($followsContext || preg_match('/^y\b|\b(ahi|alli|esa|ese)\b/', $text));
        $generalBranchQuestion = $branchesRequested && !$productsRequested && $explicitBranch === null
            && (in_array('sucursales', $branchesRequested, true) || !$refersToPreviousBranch);
        if ($generalBranchQuestion) {
            $branch = null;
        }
        $sameTopic = !$generalBranchQuestion && ($refersToPreviousBranch || (!$branchesRequested && $previous && !array_diff($intents, $previous)));
        $memory['date'] = $date ?? ($sameTopic ? ($memory['date'] ?? null) : null);
        $memory['time'] = $time ?? ($sameTopic && $date === null ? ($memory['time'] ?? null) : null);
        $memory['ambiguous_time'] = $ambiguousTime;
        $memory['intents'] = $intents;
        $memory['branch_confirmed'] = $explicitBranch !== null ? $branchConfirmed
            : ($branch && !empty($memory['branch_confirmed']));
        $memory['branch_id'] = $branch?->id;
        $memory['unknown'] = 0;
        $services = array_intersect(['delivery', 'pagos'], $intents);
        if ($services && !$branchesRequested && !$productsRequested) {
            $answers = [];
            foreach ($services as $service) {
                $info = trim((string) config("services.whatsapp_webhook.public_$service"));
                $answers[] = $info ?: match ($service) {
                    'delivery' => 'El equipo puede confirmar si hay entrega a domicilio para tu zona.',
                    'pagos' => 'El equipo puede confirmar los métodos de pago disponibles para tu compra.',
                };
            }
            return $this->result(implode("\n", $answers), $memory);
        }
        if ($timeQuestion && array_intersect($intents, ['horario', 'abierta'])) {
            $memory['pending'] = 'time';
            return $this->result($timeQuestion, $memory, 'waiting');
        }

        if ($branchesRequested && $productsRequested) {
            $combined = $this->combinedQuestion($case, $text);
            if ($combined) {
                return $combined;
            }
            $memory['intents'] = array_values($branchesRequested);
            $memory['pending'] = 'branch';
            return $this->result('¿Quieres consultar primero la sucursal o el producto?', $memory, 'waiting');
        }
        if ($productsRequested) {
            if ($step === 'order') {
                $productsRequested[] = 'pedido';
            }
            $plan = $this->product($message, $text, $branch, $memory, $productsRequested, $indicator);
        } else {
            $plan = $this->branch($branches, $branch, $memory, $branchesRequested, $indicator, $location !== null);
        }

        return $plan;
    }

    private function combinedQuestion(SupportCase $case, string $text): ?array
    {
        $parts = preg_split('/\s+y\s+(?=(?:(?:a|hasta) que hora|(?:el )?horarios?|donde|(?:que |la )?direccion|tienen?|hay|cuanto (?:vale|cuesta))\b)/', $text, 2);
        if (count($parts) !== 2) {
            return null;
        }

        $first = $this->plan($case, $parts[0], null, allowAi: false);
        if (($first['indicator'] ?? null) !== 'automatic' || !empty($first['reply'][3])) {
            return $first;
        }
        $followUp = clone $case;
        $followUp->whatsapp_context = $first['context'];
        $followUp->whatsapp_context_expires_at = now()->addMinute();
        $second = $this->plan($followUp, 'y ' . $parts[1], null, allowAi: false);
        if (($second['indicator'] ?? null) !== 'automatic' || !empty($second['reply'][3])) {
            return $second;
        }

        $combinedText = $first['reply'][0] . "\n\n" . $second['reply'][0];

        return mb_strlen($combinedText) <= 3500
            ? $this->result($combinedText, $second['context']) + ['products' => array_unique([...($first['products'] ?? []), ...($second['products'] ?? [])])]
            : null;
    }

    private function branch(Collection $branches, ?Agencia $branch, array $memory, array $intents, string $indicator, bool $fromLocation): array
    {
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
        $date = $memory['date'] ? CarbonImmutable::parse($memory['date'], WhatsAppBranchDirectory::ZONE) : $now;
        $time = $memory['time'] ?? ($date->isSameDay($now) ? $now->format('H:i') : null);
        $open = in_array('abierta', $intents, true);
        $hours = $open || (bool) array_intersect(['horario', 'sucursales'], $intents);
        $address = (bool) array_intersect(['direccion', 'sucursales', 'cercana'], $intents);
        if (!$branch && in_array('cercana', $intents, true)) {
            $memory['pending'] = 'location';
            return $this->result('Comparte tu ubicación en WhatsApp o dime qué sucursal deseas consultar.', $memory, 'waiting');
        }
        $memory['pending'] = null;
        unset($memory['attempts']);
        if (!$branch) {
            if ($branches->isEmpty()) {
                return $this->result('Por ahora no tengo horarios de sucursales para compartir.', $memory, 'waiting');
            }
            $messages = $this->directory->directoryMessages($branches, $date, $open ? $time : null);
            $first = array_shift($messages);
            $plan = $this->result($first, $memory, $indicator) + ['introduce' => false];
            $plan['reply'][3] = array_map(fn ($message) => [$message, null], $messages);

            return $plan;
        }

        $result = $this->directory->details($branch, $hours, $address);
        if ($hours && ($open || $memory['date'] || $memory['time'])) {
            $windows = $this->directory->scheduled($branch, $date);
            if ($windows === null) {
                $result .= "\nPor ahora solo tengo el horario informado. No puedo confirmar la atención para ese momento.";
            } else {
                $result = $this->directory->details($branch, false, $address);
                $label = $date->format('d/m/Y');
                $ranges = array_map(fn ($window) => implode(' a ', $window), $windows);
                $result .= "\nHorario programado para el $label: " . ($ranges ? implode(', ', $ranges) . '.' : 'sin atención programada.');
                if ($time !== null && ($open || $memory['time'])) {
                    $within = $this->directory->isWithinHours($windows, $time);
                    $result .= $within ? "\nEl horario indica atención a las $time." : "\nEl horario no indica atención a las $time.";
                    if (!$within && $open) {
                        $alternatives = $branches->reject(fn (Agencia $candidate) => $candidate->id === $branch->id)
                            ->filter(fn (Agencia $candidate) => $this->directory->isWithinHours($this->directory->scheduled($candidate, $date) ?? [], $time))
                            ->pluck('nombre');
                        if ($alternatives->isNotEmpty()) {
                            $result .= "\nSegún horario, atienden a esa hora: " . $alternatives->implode(', ') . '.';
                        }
                    }
                }
            }
        }
        if ($fromLocation) {
            $result = "La sucursal más cercana de las que tienen ubicación registrada es:\n$result";
        }
        return $this->result($result, $memory, $indicator);
    }

    private function product(string $message, string $normalized, ?Agencia $branch, array $memory, array $intents, string $indicator): array
    {
        $order = in_array('pedido', $intents, true);
        $availability = in_array('disponibilidad', $intents, true);
        $priceRequested = in_array('precio', $intents, true);
        $allBranches = !$branch && $availability && preg_match('/\b(todas las sucursales|en que sucursales|alguna sucursal)\b/', $normalized);
        $amountText = $this->language->normalize(preg_replace('/(?<=\d),(?=\d)/', '.', $message));
        if (preg_match('/\b(?:hasta|maximo|presupuesto de) (\d{1,5}(?:[.,]\d{1,2})?) ?(?:bs\b|bolivianos?\b)/', $amountText, $budget)) {
            $memory['budget'] = (float) str_replace(',', '.', $budget[1]);
            $priceRequested = true;
            $message = trim(str_replace($budget[0], '', $amountText));
        } elseif (empty($memory['pending']) && !preg_match('/\b(ese|esa|precio|mas barato)\b/', $normalized)) {
            unset($memory['budget']);
        }
        if (preg_match('/\b(\d{1,4}|una|uno|dos|tres|cuatro|cinco)\s*(unidades?|piezas?)\b/', $normalized, $quantity)) {
            $numbers = ['una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5];
            $memory['quantity'] = max(1, $numbers[$quantity[1]] ?? (int) $quantity[1]);
            $message = str_replace($quantity[0], '', $normalized);
        }
        $product = null;
        $choices = $memory['product_choices'] ?? [];
        if ($choices && ($memory['pending'] ?? null) === 'presentation') {
            if (ctype_digit($normalized) && isset($choices[(int) $normalized - 1])) {
                $product = $this->catalog->find($choices[(int) $normalized - 1]);
            } elseif (preg_match('/\bel de (\d{1,4})\b/', $normalized, $size)) {
                $options = collect($choices)->map(fn ($id) => $this->catalog->find($id))->filter()
                    ->filter(fn (Product $item) => preg_match('/\b' . $size[1] . '(?:\s*(?:ml|g|gr))?\b/i', $item->nombre));
                $product = $options->count() === 1 ? $options->first() : null;
            }
        }
        if ($branch) {
            $message = $this->directory->withoutBranch($message, $branch);
        }
        if ($allBranches) {
            $message = preg_replace('/\b(todas las sucursales|en que sucursales|alguna sucursal)\b/', '', $this->language->normalize($message));
        }
        $contextReference = $branch || preg_match('/\b(el de|la de|ese|esa|otra|otro|ahi|precio|stock)\b/', $normalized);
        $matches = $product ? collect([$product]) : $this->catalog->search($message);
        if ($matches->isEmpty() && $contextReference && isset($memory['product_id']) && $this->catalog->isReference($message)) {
            $remembered = $this->catalog->find($memory['product_id']);
            $matches = $remembered ? collect([$remembered]) : collect();
        }
        if ($matches->isEmpty()) {
            if (!$choices && $this->catalog->isReference($message) && ($memory['pending'] ?? null) !== 'product') {
                $memory['pending'] = 'product';
                return $this->result('¿Qué producto y presentación buscas?', $memory, 'waiting');
            }
            return $this->handoff($memory, 'La consulta de producto necesita revisión del equipo', null,
                'El equipo puede orientarte sobre cómo continuar con tu consulta. La dejé pendiente para revisión.');
        }
        if (isset($memory['budget']) && $branch && $priceRequested) {
            $matches = $matches->filter(function (Product $candidate) use ($branch, $memory) {
                $price = $this->catalog->priceValue($candidate, $branch);
                return $price !== null && $price <= $memory['budget'];
            })->values();
            if ($matches->isEmpty()) {
                return $this->result('Por ahora no encontré una opción autorizada con precio confirmado dentro de ese presupuesto.', $memory);
            }
        }
        if ($matches->count() > 1) {
            $memory['product_choices'] = $matches->pluck('id')->all();
            $memory['pending'] = 'presentation';
            $options = $matches->values()->map(fn (Product $item, $index) => ($index + 1) . ". $item->nombre")->implode("\n");
            return $this->result("¿Cuál presentación buscas? Responde con su número.\n$options", $memory, 'waiting')
                + ['products' => $memory['product_choices']];
        }
        $product = $matches->first();
        if (($memory['product_id'] ?? null) !== $product->id && !isset($quantity[1])) {
            unset($memory['quantity']);
        }
        $memory['product_id'] = $product->id;
        $memory['product_choices'] = [];
        $memory['pending'] = null;
        if ($allBranches && !$priceRequested && !$order) {
            $available = $this->availableBranches($product, $memory['quantity'] ?? 1);
            $details = $available->isNotEmpty()
                ? 'Disponibilidad registrada en ' . $available->implode(', ') . '.'
                : 'Por ahora no puedo confirmar disponibilidad en las sucursales.';
            return $this->result("*$product->nombre*\n$details", $memory) + ['products' => [$product->id]];
        }
        if (!$branch && ($order || $availability || $priceRequested)) {
            $memory['pending'] = 'product_branch';
            return $this->result("Encontré *$product->nombre*. ¿En qué sucursal deseas consultarlo?", $memory, 'waiting')
                + ['products' => [$product->id]];
        }
        if ($order) {
            return $this->handoff($memory, 'Solicitud sobre un producto autorizado, pendiente de revisión', null);
        }
        $lines = ["*$product->nombre*"];
        if ($branch) {
            $lines[] = "Sucursal: $branch->nombre.";
        }
        if ($availability) {
            $quantity = $memory['quantity'] ?? 1;
            $confirmed = $this->catalog->availability($product, $branch, $quantity);
            $lines[] = match ($confirmed) {
                true => $quantity > 1 ? "El inventario indica disponibilidad para $quantity unidades." : 'El inventario indica disponibilidad.',
                false => $quantity > 1 ? 'El inventario no indica disponibilidad para esa cantidad.' : 'El inventario no indica disponibilidad.',
                null => 'Por ahora no puedo confirmar la disponibilidad.',
            };
            if ($confirmed === false) {
                $other = $this->availableBranches($product, $quantity, $branch->id);
                if ($other->isNotEmpty()) {
                    $lines[] = 'Disponible según inventario en ' . $other->implode(', ') . '.';
                }
            }
        }
        if ($priceRequested) {
            $price = $this->catalog->price($product, $branch);
            $lines[] = $price ? "Precio en sucursal: Bs $price." : 'El precio se puede consultar con el equipo.';
        }
        return $this->result(implode("\n", $lines), $memory, $indicator) + ['products' => [$product->id]];
    }

    private function availableBranches(Product $product, int $quantity, ?int $except = null): Collection
    {
        return $this->directory->active()
            ->filter(fn (Agencia $branch) => (int) $branch->id !== $except && $this->catalog->availability($product, $branch, $quantity) === true)
            ->pluck('nombre');
    }

    private function result(string $text, array $memory, string $indicator = 'automatic'): array
    {
        return ['reply' => [$text, 'conversation'], 'context' => $memory, 'indicator' => $indicator, 'reason' => null, 'branch' => null];
    }

    private function handoff(array $memory, string $reason, ?int $branch, ?string $text = null): array
    {
        return ['reply' => [$text ?? 'Tu consulta quedó pendiente para que una persona del equipo pueda continuar contigo.', null],
            'context' => [], 'indicator' => 'human', 'reason' => $reason,
            'branch' => $branch ?? (!empty($memory['branch_confirmed']) ? $memory['branch_id'] : null)];
    }
}
