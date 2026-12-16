<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Product;
use App\Models\SupportCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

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
        private WhatsAppProductCatalog $catalog, private WhatsAppAiExamples $examples, private WhatsAppPromotions $promotions)
    {
    }

    public function plan(SupportCase $case, string $message, ?string $choice, ?array $location = null, ?array $topics = null): ?array
    {
        if ($case->source === 'messenger' && preg_match('/\Asupport:(price|stock):([1-9]\d{0,17})(?::([1-9]\d{0,8}))?\z/', $choice ?? '', $action)) {
            // A persisted card can be older than the current conversation or catalog policy.
            $product = $this->catalog->find((int) $action[2]);
            if (!$product) {
                return $this->handoff([], 'Revisar presentación del catálogo', null,
                    'El equipo te ayudará a revisar esta presentación.');
            }
            $context = ['product_id' => $product->id, 'price_without_branch' => true];
            if ($action[1] === 'price') {
                $price = $this->catalog->pricingDetails($product)['precio_final_bs'] ?? null;
                $text = $price ? "💰 {$product->nombre}\nPrecio: Bs {$price}"
                    : "El equipo puede confirmarte el precio de {$product->nombre}.";
            } else {
                $quantity = $context['quantity'] = (int) ($action[3] ?? 1);
                $available = $this->directory->active()->filter(fn (Agencia $branch) =>
                    $this->catalog->availability($product, $branch, $quantity) === true);
                $text = $available->isNotEmpty() ? $this->formatAllBranchesProductText($product, $available)
                    : ($this->isConfirmedOutOfStockEverywhere($product, $quantity) ? $this->formatOutOfStockProductText($product, $quantity)
                        : "El equipo puede confirmar la disponibilidad de {$product->nombre}.");
            }
            return $this->result($text, $context) + ['introduce' => false, 'products' => [$product->id],
                'availability_directory' => $action[1] === 'stock', 'skip_ai_rewrite' => true];
        }
        $step = $case->whatsapp_bot_step;
        $expired = $case->whatsapp_context_expires_at?->isPast();
        $memory = !$expired ? ($case->whatsapp_context ?? []) : [];
        if (in_array($choice, ['support:greet:store', 'support:greet:android'], true)) {
            $link = $choice === 'support:greet:store'
                ? "Visita nuestra tienda en línea\nhttps://farmaciasantidaddivina.com/"
                : "Descarga nuestra app para Android\nhttps://play.google.com/store/apps/details?id=com.adimer.san2";
            return $this->result($link, $memory) + ['introduce' => false, 'skip_ai_rewrite' => true];
        }
        if ($case->source === 'messenger' && ($choice === 'support:greet:more' || str_starts_with($choice ?? '', 'support:next:'))) {
            $text = '¿Cómo podemos ayudarte?';
            $rows = [
                ['id' => 'support:greet:hours', 'title' => 'Horarios'],
                ['id' => 'support:menu:4', 'title' => 'Asesor'],
                ['id' => 'support:greet:complaints', 'title' => 'Reclamos'],
            ];
            if ($choice !== 'support:greet:more') {
                $last = $case->messages()->where('author', 'bot')->latest('id')->first();
                $menu = $last?->payload['interactive'] ?? [];
                $rows = $menu['remaining'] ?? [];
                if ($expired || !$rows || ($menu['action']['buttons'][2]['reply']['id'] ?? '') !== $choice) {
                    return $this->greetingSuggestionsPlan([]);
                }
                $text = 'Elige una opción';
                if (str_starts_with($rows[0]['id'], 'support:prod:')) {
                    $items = collect($rows)->map(fn ($row) => $this->catalog->find((int) substr($row['id'], strlen('support:prod:'))))->filter();
                    if ($items->isEmpty()) {
                        return $this->result('Ya no hay más presentaciones disponibles. ¿Qué producto buscas?', []);
                    }
                    $rows = $this->buildProductChoiceInteractive($items, max(1, (int) ($memory['quantity'] ?? 1)))['action']['sections'][0]['rows'];
                }
            }
            $plan = $this->result($text, $memory) + ['introduce' => false];
            $plan['reply'][2] = ['type' => 'list', 'action' => ['sections' => [['rows' => $rows]]]];
            return $plan;
        }
        if ($expired && in_array($step, ['branch', 'product', 'order'], true)) {
            $step = 'conversation';
        }
        if ($choice === null && $location === null && ($intake = app(WhatsAppOrderIntake::class)->detect($message)) !== null) {
            return app(WhatsAppOrderIntake::class)->buildBotPlan($intake, $case);
        }
        if ($choice === null && $location === null
            && ($shipping = app(WhatsAppInterdepartmentalShipping::class)->plan($case, $message)) !== null) {
            return $shipping;
        }
        $text = $this->language->normalize(mb_substr($message, 0, 500));
        $intents = $this->language->detect($text);
        if ($intents === ['desconocida'] && !empty($memory['product_id']) && preg_match('/^(?:y )?en que sucursal(?:es)?[ .]*$/', $text)) {
            $intents = ['disponibilidad'];
        }
        if (in_array('direccion', $intents, true)
            && !array_intersect($intents, ['urgencia', 'farmaceutica', 'manipulacion', 'queja', 'humano', 'seguimiento'])
            && preg_match('/\b(?:en\s+)?donde\s+(?:hay|tiene[ns]?|vende[ns]?|lo\s+tiene[ns]?|la\s+tiene[ns]?|encuentro|consigo)\b/', $text)
            && ($this->catalog->search($message)->isNotEmpty() || !empty($memory['product_id']))
        ) {
            $intents = in_array('precio', $intents, true) ? ['disponibilidad', 'precio'] : ['disponibilidad'];
        }
        if ($intents === ['horario'] && preg_match('/\bdia y noche\b/', $text)
            && !preg_match('/\b(horari[oa]s?|orari[oa]s?|a que hora|hasta que hora|atiend[ea]n?|atienes|atencion|abren?|cierran?|24\s*(?:horas?|hrs?|h)|todo el dia)\b/', $text)
            && $this->catalog->search($message)->isNotEmpty()) {
            $intents = ['disponibilidad'];
        }
        $intent = $intents[0];
        if ($choice === null && $location === null && !isset(self::HANDOFFS[$intent])
            && ($followUp = $this->productPriceOrMapFollowUp($message, $memory)) !== null) {
            return $followUp;
        }
        unset($memory['price_without_branch'], $memory['pending_price_confirmation']);
        if (in_array($text, ['0', 'menu'], true)) {
            return null;
        }
        if ($intent === 'identidad') {
            return $this->result(
                "Te atiende el equipo de *Farmacias Santidad Divina* en Oruro. Con gusto puedo ayudarte a revisar:\n• Horarios y sucursales abiertas ahora o en feriados\n• Direcciones y mapas de nuestras sucursales\n• Disponibilidad y precio de productos autorizados\n• Promociones vigentes y opciones de entrega",
                $memory
            ) + ['introduce' => false, 'ai_facts' => ['capacidades' => 'Atención de Farmacias Santidad Divina: horarios y sucursales abiertas, direcciones, precios y disponibilidad de productos autorizados, y promociones vigentes.']];
        }
        if ($intent === 'saludo') {
            return $this->greetingSuggestionsPlan($memory);
        }
        if ($intent === 'agradecimiento' || $intent === 'despedida') {
            return $this->result($intent === 'agradecimiento' ? '¡Con gusto!' : '¡Hasta luego!', $memory);
        }

        $branches = $this->directory->active();
        $matches = $this->directory->match($text, $branches);
        $exact = $this->directory->match($text, $matches, false);
        $explicitBranch = $matches->count() === 1 ? (int) $matches->first()->id : null;
        $branchConfirmed = $exact->count() === 1;
        if (in_array($choice, ['support:greet:branches', 'support:greet:hours', 'support:product:branches', 'support:product:hours'], true)) {
            $choiceIntents = match ($choice) {
                'support:greet:branches', 'support:product:branches' => ['sucursales', 'direccion'],
                'support:greet:hours' => ['abierta', 'horario'],
                'support:product:hours' => ['horario'],
            };
            $memory['date'] = null;
            $memory['time'] = null;
            $memory['branch_id'] = null;
            $memory['branch_confirmed'] = false;
            $memory['intents'] = $choiceIntents;
            $plan = $this->branch($branches, null, $memory, $choiceIntents, 'automatic', false, false);
            if (in_array($choice, ['support:greet:branches', 'support:product:branches'], true) && !empty($plan['reply'][0])) {
                $plan['reply'][0] = str_replace(
                    '*Sucursales de Santidad Divina*',
                    '¡Con gusto! 😊 Aquí tienes nuestras sucursales de *Farmacias Santidad Divina* con sus direcciones y horarios:',
                    $plan['reply'][0]
                ) . "\n\nSi deseas consultar algún producto en una de ellas, dime cuál te interesa.";
            } elseif ($choice === 'support:product:hours' && !empty($plan['reply'][0])) {
                $plan['reply'][0] = str_replace(
                    'Estos son los horarios de nuestras sucursales:',
                    '¡Con gusto! 😊 Aquí tienes los horarios de atención de nuestras sucursales de *Farmacias Santidad Divina*:',
                    $plan['reply'][0]
                ) . "\n\n¿Te gustaría consultar alguna sucursal o producto en particular?";
            }
            return $plan;
        }
        if ($choice === 'support:greet:products') {
            $memory['pending'] = 'product';
            $memory['intents'] = ['producto'];
            return $this->result(
                "¡Con gusto! 😊 Cuéntame, ¿qué producto estás buscando?\nEn cuanto me digas el nombre, te ayudo a revisar en qué sucursales está disponible y su precio.",
                $memory,
                'waiting'
            ) + ['introduce' => false];
        }
        if ($choice === 'support:greet:complaints') {
            return $this->handoff(
                $memory,
                'Queja o reclamo',
                $branchConfirmed ? $explicitBranch : null,
                'Lamentamos mucho cualquier inconveniente que hayas tenido. 🙏 Tu consulta ya quedó derivada con prioridad para que una persona de nuestro equipo te atienda personalmente en breve.'
            );
        }
        if ($choice === 'support:product:pharmacist') {
            [$pharmaBranch, $pharmaText] = $this->resolvePharmacistHandoff(
                $branches,
                $branchConfirmed ? $explicitBranch : null
            );
            return $this->handoff(
                $memory,
                'Solicitó hablar con un Profesional Farmacéutico',
                $pharmaBranch,
                $pharmaText
            );
        }
        if (is_string($choice) && str_starts_with($choice, 'support:media:')) {
            $mediaKind = substr($choice, strlen('support:media:'));
            [$pharmaBranch, $basePharmaText] = $this->resolvePharmacistHandoff(
                $branches,
                $branchConfirmed ? $explicitBranch : null
            );
            $intro = match ($mediaKind) {
                'image' => '¡Gracias por enviarnos tu imagen! 😊 Para revisarla con detalle (ya sea una receta o un producto)',
                'document' => '¡Gracias por enviarnos tu documento! 😊 Para revisarlo con detalle',
                'audio', 'voice' => '¡Gracias por tu mensaje de voz! 😊 Para escucharlo con atención y ayudarte bien',
                default => '¡Gracias por tu archivo! 😊 Para revisarlo personalmente',
            };
            $mediaReply = str_contains($basePharmaText, '24 horas')
                ? "$intro, " . lcfirst($basePharmaText)
                : "$intro, te estamos comunicando con un *Profesional Farmacéutico* para atenderte en breve.";

            return $this->handoff($memory, 'Archivo multimedia recibido para revisión farmacéutica', $pharmaBranch, $mediaReply);
        }
        if ($choice === 'support:product:promotions') {
            $memory['pending'] = null;
            $promo = $this->promotions->formatReply(null, '');
            return $this->result($promo['text'], $memory, 'automatic') + [
                'introduce' => false,
                'ai_promotions' => $promo['promotions'],
            ];
        }
        if (isset(self::HANDOFFS[$intent]) || $choice === 'support:menu:4' || ($step === 'menu' && $text === '4')) {
            $intent = isset(self::HANDOFFS[$intent]) ? $intent : 'humano';
            if (!$branchConfirmed && ($matches->isNotEmpty() || preg_match('/\b(otra|otro)\b/', $text))) {
                unset($memory['branch_confirmed']);
            }
            $handoffBranch = $branchConfirmed ? $explicitBranch : null;
            $handoffText = match ($intent) {
                'urgencia' => '⚠️ Si hay peligro inmediato, por favor busca atención médica de emergencia ahora mismo. Tu mensaje ya quedó priorizado para nuestro equipo.',
                'queja' => 'Lamentamos mucho cualquier inconveniente que hayas tenido. 🙏 Ya derivamos tu mensaje con prioridad para que una persona de nuestro equipo te atienda personalmente en breve.',
                default => null,
            };
            if ($intent === 'farmaceutica') {
                [$handoffBranch, $handoffText] = $this->resolvePharmacistHandoff($branches, $handoffBranch);
                if (preg_match('/\b(duele|dolor\w*|fiebre|tos|gripe|resfri\w*|malestar|siento mal|estoy mal|diarrea|vomit\w*|nauseas?|mareos?|infeccion|ardor|herida)\b/', $text)) {
                    $handoffText = "Deseamos que te sientas mejor pronto. 🙏 " . $handoffText;
                }
            }
            return $this->handoff($memory, self::HANDOFFS[$intent], $handoffBranch, $handoffText);
        }

        if (preg_match('/^support:menu:[1-3]$/', $choice ?? '') || ($step === 'menu' && !$memory && preg_match('/^[1-3]$/', $text))) {
            return null;
        }
        if (preg_match('/^support:prod:([1-9][0-9]{0,17})$/', $choice ?? '', $prodParts)) {
            $picked = $this->catalog->find((int) $prodParts[1]);
            if ($picked) {
                $memory['product_choices'] = [$picked->id];
                $memory['pending'] = 'presentation';
                $rememberedBranch = (!empty($memory['branch_explicit_for_choices']) && !empty($memory['branch_id']))
                    ? $branches->firstWhere('id', (int) $memory['branch_id'])
                    : null;
                $memory['pending_all_branches'] = $rememberedBranch === null;
                $intents = !empty($memory['pending_price']) ? ['disponibilidad', 'precio'] : ['disponibilidad'];
                if (!empty($memory['pending_promo'])) {
                    $intents[] = 'promociones';
                }
                return $this->product('1', '1', $rememberedBranch, $memory, array_values(array_unique($intents)), 'automatic');
            }
        }
        $choiceProductBranch = false;
        if (preg_match('/^support:branch:([1-9][0-9]{0,17})$/', $choice ?? '', $parts)
            || ($step === 'branch' && preg_match('/^([1-9][0-9]{0,17})$/', $text, $parts))) {
            $explicitBranch = $branches->contains('id', (int) $parts[1]) ? (int) $parts[1] : null;
            $branchConfirmed = $explicitBranch !== null;
            if (!empty($memory['product_id']) && (
                ($memory['pending'] ?? null) === 'product_branch'
                || (bool) array_intersect($memory['intents'] ?? [], self::PRODUCT_INTENTS)
            )) {
                $choiceProductBranch = true;
                $asksPrice = !empty($memory['pending_price']) || in_array('precio', $memory['intents'] ?? [], true);
                $intents = $asksPrice ? ['disponibilidad', 'precio'] : ['disponibilidad'];
            } else {
                $intents = array_values(array_intersect($memory['intents'] ?? [], self::BRANCH_INTENTS)) ?: ['horario', 'direccion'];
            }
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

        $orderBranchId = !empty($memory['order_branch_id'])
            ? (int) $memory['order_branch_id']
            : (($case->order_id && $case->agencia_id) ? (int) $case->agencia_id : null);
        $branchId = $explicitBranch ?? ($memory['branch_id'] ?? $orderBranchId);
        $asksForAnotherBranch = $explicitBranch === null
            && !WhatsAppIntentDetector::isProductRejectionText($text)
            && preg_match('/\b(otra|otro|esa\s+no|ese\s+no|ahi\s+no|alli\s+no|en\s+esa\s+no)\b/', $text);
        if ($asksForAnotherBranch) {
            $branchId = null;
            $memory['pending'] = !empty($memory['product_id']) ? 'product_branch' : 'branch';
        }
        if ($matches->count() > 1) {
            $branchId = null;
        }
        $branch = $branches->firstWhere('id', $branchId);

        if ($choice === null && $location === null && (!empty($memory['product_id']) || !empty($memory['product_choices']))
            && WhatsAppIntentDetector::isProductRejectionText($text)
        ) {
            $rejectionOutcome = $this->handleProductRejection($message, $text, $memory);
            if (isset($rejectionOutcome['plan'])) {
                return $rejectionOutcome['plan'];
            }
            if (isset($rejectionOutcome['re_search'])) {
                $memory = $rejectionOutcome['memory'];
                $message = $rejectionOutcome['re_search'];
                $text = $this->language->normalize($message);
                $intents = $this->language->detect($text);
                if ($intents === ['desconocida']) {
                    $intents = ['disponibilidad'];
                }
                $intent = $intents[0];
            }
        }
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

        if ($intents === ['desconocida'] && ($learned = $this->examples->lookup($text))) {
            $intents = [$learned];
        }

        if ($intents === ['desconocida'] && $topics) {
            $intents = array_values(array_intersect($topics, WhatsAppIntentDetector::OPERATIONAL)) ?: $intents;
        }
        $indicator = 'automatic';
        if ($intents === ['desconocida'] && $this->isCommercialAssistanceRequest($text)) {
            return $this->commercialAssistanceMenuPlan($memory, $text);
        }
        if ($intents === ['desconocida']) {
            $memory['unknown'] = ($memory['unknown'] ?? 0) + 1;
            return $memory['unknown'] >= 2
                ? $this->handoff($memory, 'El asistente no pudo comprender la consulta', $explicitBranch)
                : $this->result('Disculpa, no logré captar del todo tu consulta 😊. ¿Puedes contarme un poco más? Con gusto te ayudo con horarios, direcciones, promociones o disponibilidad y precios de productos (o si prefieres, te comunico con una persona del equipo).', $memory, $indicator === 'automatic' ? 'waiting' : $indicator);
        }

        $branchesRequested = array_intersect($intents, self::BRANCH_INTENTS);
        $productsRequested = array_intersect($intents, self::PRODUCT_INTENTS);
        $promotionsRequested = in_array('promociones', $intents, true);
        $asksPluralBranches = (bool) preg_match('/\b(sucur[sz]ales|direcciones|ubicaciones|todas|cuales|abiertas)\b/', $text);
        $hasOrderBranchDefault = $orderBranchId !== null && !$asksForAnotherBranch && !$asksPluralBranches;
        $refersToPreviousBranch = !$asksForAnotherBranch && ($hasOrderBranchDefault || $followsContext || ($branch && $time !== null)
            || preg_match('/^y\b|\b(ahi|alli|esa|ese)\b/', $text));
        $generalBranchQuestion = $branchesRequested && !$productsRequested && !$promotionsRequested && $explicitBranch === null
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
        if ($services && !$branchesRequested && !$productsRequested && !$promotionsRequested) {
            $asksInvoice = (bool) preg_match('/\b(factura[sn]?|nit)\b/', $text);
            $answers = [];
            foreach ($services as $service) {
                if ($service === 'pagos' && $asksInvoice) {
                    $answers[] = '¡Claro! 😊 Emitimos factura en todas nuestras sucursales; solo indícanos tu NIT o CI y razón social al momento de tu compra.';
                    if (!preg_match('/\b(qr|tarjeta|efectivo|transferencia|formas? de pago|metodos? de pago|medios? de pago)\b/', $text)) {
                        continue;
                    }
                }
                $info = trim((string) config("services.whatsapp_webhook.public_$service"));
                $answers[] = $info ?: match ($service) {
                    'delivery' => 'La disponibilidad y tarifa de envío a domicilio dependen de tu ubicación en Oruro. Si deseas coordinar un envío, con gusto te comunicamos con una persona de nuestro equipo.',
                    'pagos' => 'En nuestras sucursales puedes pagar en efectivo o mediante código QR; para otros medios de pago específicos, nuestro equipo te confirma al instante.',
                };
            }
            return $this->result(implode("\n", $answers), $memory);
        }
        if ($promotionsRequested && !$branchesRequested) {
            $cleanPromoMsg = $branch ? $this->directory->withoutBranch($message, $branch) : $message;
            $hasRestricted = $this->catalog->hasRestrictedMatch($cleanPromoMsg);
            $hasProductMatch = !$hasRestricted && $this->catalog->search($cleanPromoMsg)->isNotEmpty();
            $refersToRememberedProduct = !$hasRestricted && !empty($memory['product_id'])
                && preg_match('/\b(ese|esa|este|esta)\b/', $text);
            if ($hasRestricted || $hasProductMatch || $refersToRememberedProduct || array_intersect($productsRequested, ['precio', 'pedido'])) {
                $productsRequested = array_values(array_unique([...$productsRequested, 'precio', 'promociones']));
            } else {
                $memory['pending'] = null;
                unset($memory['product_id'], $memory['product_choices'], $memory['branch_explicit_for_choices'], $memory['pending_promo']);
                $promo = $this->promotions->formatReply($branch, $cleanPromoMsg);
                return $this->result($promo['text'], $memory, $indicator) + [
                    'introduce' => false,
                    'ai_promotions' => $promo['promotions'],
                ];
            }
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
            $productBranch = $branch;
            if (!$choiceProductBranch && !$explicitBranch && !empty($memory['branch_id'])
                && !preg_match('/\b(ahi|alli|esa|ese|misma|mismo)\b/', $text)
                && !$this->catalog->isReference($text)) {
                $startsWithGreeting = (bool) preg_match('/^(?:hola|ola|buenas|buenos dias|buenas tardes|buenas noches)\b/', $text);
                $preliminary = $this->catalog->search($message);
                if ($startsWithGreeting
                    || ($preliminary->isNotEmpty() && (int) $preliminary->first()->id !== (int) ($memory['product_id'] ?? 0))
                    || $this->catalog->hasRestrictedMatch($message, true)
                ) {
                    $productBranch = null;
                }
            }
            $plan = $this->product($choiceProductBranch ? '' : $message, $text, $productBranch, $memory, $productsRequested, $indicator, $step === 'product');
        } else {
            $allDay = (bool) preg_match('/\b(24\s*(?:horas?|hrs?|h)|todo el dia|dia y noche)\b/', $text);
            $plan = $this->branch($branches, $branch, $memory, $branchesRequested, $indicator, $location !== null, $allDay);
        }

        return $plan;
    }

    private function combinedQuestion(SupportCase $case, string $text): ?array
    {
        $parts = preg_split('/\s+y\s+(?=(?:(?:a|hasta) que hora|(?:el )?horarios?|donde|(?:que |la )?direccion|tienen?|hay|cuanto (?:vale|cuesta))\b)/', $text, 2);
        if (count($parts) !== 2) {
            return null;
        }

        $first = $this->plan($case, $parts[0], null);
        if (($first['indicator'] ?? null) !== 'automatic' || !empty($first['reply'][3])) {
            return $first;
        }
        $followUp = clone $case;
        $followUp->whatsapp_context = $first['context'];
        $followUp->whatsapp_context_expires_at = now()->addMinute();
        $second = $this->plan($followUp, 'y ' . $parts[1], null);
        if (($second['indicator'] ?? null) !== 'automatic' || !empty($second['reply'][3])) {
            return $second;
        }

        $combinedText = $first['reply'][0] . "\n\n" . $second['reply'][0];

        return mb_strlen($combinedText) <= 3500
            ? $this->result($combinedText, $second['context']) + ['products' => array_unique([...($first['products'] ?? []), ...($second['products'] ?? [])])]
            : null;
    }

    private function branch(Collection $branches, ?Agencia $branch, array $memory, array $intents, string $indicator, bool $fromLocation, bool $allDay = false): array
    {
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
        $date = !empty($memory['date']) ? CarbonImmutable::parse($memory['date'], WhatsAppBranchDirectory::ZONE) : $now;
        if ($allDay) {
            $matches = ($branch ? collect([$branch]) : $branches)->filter(function (Agencia $candidate) use ($date) {
                $windows = $this->directory->scheduled($candidate, $date);
                if ($windows !== null) {
                    sort($windows);
                    $end = '00:00';
                    foreach ($windows as [$start, $finish]) {
                        if ($start > $end) {
                            return false;
                        }
                        $end = max($end, $finish);
                    }
                    return $end === '24:00';
                }
                return (bool) preg_match('/\b24\s*(?:horas?|hrs?|h)\b/i', (string) $candidate->horario);
            });
            $memory['branch_id'] = $matches->count() === 1 ? $matches->first()->id : null;
            $memory['branch_confirmed'] = $matches->count() === 1;
            $memory['pending'] = null;
            $text = $matches->isEmpty()
                ? 'Por ahora no tengo una sucursal registrada con atención de 24 horas para esa fecha. Puedes consultar el horario de una sucursal.'
                : $matches->map(function (Agencia $candidate) use ($date) {
                    $schedule = $this->directory->scheduled($candidate, $date) === null
                        ? 'Su horario habitual registrado indica atención de 24 horas.'
                        : 'Su horario programado para el ' . $date->format('d/m/Y') . ' cubre las 24 horas.';
                    $label = WhatsAppBranchDirectory::proseName($candidate);
                    return "*$label*\n$schedule" . ($candidate->direccion ? "\nDirección: $candidate->direccion" : '');
                })->implode("\n\n");
            return $this->result($text, $memory, $indicator) + ['introduce' => false];
        }
        $time = $memory['time'] ?? ($date->isSameDay($now) ? $now->format('H:i') : null);
        $open = in_array('abierta', $intents, true) || !empty($memory['time']);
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
            $hoursOnly = $hours && !$open && !$address;
            $addressOnly = $address && !$hours && !$open;
            $customHeading = null;
            if ($open && $time !== null && !in_array('sucursales', $intents, true)) {
                $isRightNow = empty($memory['time']) && (empty($memory['date']) || $date->isSameDay($now));
                $openCount = $branches->filter(fn (Agencia $candidate) =>
                    $this->directory->isWithinHours($this->directory->scheduled($candidate, $date) ?? [], $time))->count();
                $moment = $this->directory->formatMoment($date, $time);
                if ($isRightNow && $openCount === $branches->count()) {
                    $customHeading = "¡Gracias por tu consulta! 😊 En este momento (*$moment*, hora de Bolivia) todas nuestras sucursales están abiertas:";
                } elseif ($isRightNow && $openCount > 0) {
                    $customHeading = "¡Gracias por tu consulta! 😊 En este momento (*$moment*, hora de Bolivia) estas son nuestras sucursales en atención:";
                } elseif ($openCount > 0) {
                    $time12 = trim(preg_replace('/^\S+\s+/', '', $moment));
                    $whenLabel = !empty($memory['date']) ? "el *$moment*" : "a las *$time12*";
                    $customHeading = "¡Con gusto! 😊 Este es el estado de nuestras sucursales $whenLabel (hora de Bolivia):";
                }
            }
            $messages = $this->directory->directoryMessages($branches, $date, $open ? $time : null, $hoursOnly, $addressOnly, $customHeading);
            $first = array_shift($messages);
            $plan = $this->result($first, $memory, $indicator) + ['introduce' => false];
            $plan['reply'][3] = array_map(fn ($message) => [$message, null], $messages);

            if ($open && $time !== null && !in_array('sucursales', $intents, true)) {
                $openBranches = $branches->filter(fn (Agencia $candidate) =>
                    $this->directory->isWithinHours($this->directory->scheduled($candidate, $date) ?? [], $time))->values();
                if ($openBranches->count() === 1) {
                    $selected = $openBranches->first();
                    $selectedLabel = WhatsAppBranchDirectory::proseName($selected);
                    if (!empty($memory['time'])) {
                        $time12 = trim(preg_replace('/^\S+\s+/', '', $this->directory->formatMoment($date, $time)));
                        $dirNote = trim((string) $selected->direccion) !== '' ? ' (📍 ' . trim((string) $selected->direccion) . ')' : '';
                        $plan['reply'][0] = "¡Sí! 😊 A las *{$time12}* atiende nuestra sucursal *{$selectedLabel}*{$dirNote}.";
                        $plan['reply'][3] = [];
                    }
                    $plan['compact_fallback'] = true;
                    $plan['ai_context'] = array_replace($memory, ['branch_id' => $selected->id, 'branch_confirmed' => true]);
                    $plan['ai_facts'] = [
                        'atencion' => in_array(['00:00', '24:00'], $this->directory->scheduled($selected, $date) ?? [], true)
                            ? "{$selectedLabel} tiene atención programada las 24 horas el " . $date->format('d/m/Y') . '.'
                            : "El horario registrado de {$selectedLabel} indica atención a las $time.",
                        'direccion' => $selected->direccion ? "Estamos en {$selected->direccion}." : 'La dirección está por confirmar.',
                    ];
                } elseif ($openBranches->isEmpty()) {
                    $plan['compact_fallback'] = true;
                    $hasUnverifiedHours = $branches->contains(fn (Agencia $candidate) => $this->directory->scheduled($candidate, $date) === null);
                    $plan['ai_facts'] = [
                        'atencion' => $hasUnverifiedHours
                            ? "No tengo un horario verificado que confirme atención a las $time. ¿Qué sucursal te interesa?"
                            : "Según los horarios registrados, ninguna sucursal tiene atención programada a las $time.",
                    ];
                }
            }

            return $plan;
        }

        $result = $this->formatSingleBranchReply($branches, $branch, $date, $time, $hours, $address, $open, !empty($memory['date']), !empty($memory['time']), $fromLocation);

        return $this->result($result, $memory, $indicator);
    }

    public function formatSingleBranchReply(
        Collection $branches,
        Agencia $branch,
        CarbonImmutable $date,
        ?string $time,
        bool $hours,
        bool $address,
        bool $open,
        bool $hasDate,
        bool $hasTime,
        bool $fromLocation = false,
    ): string {
        $result = $this->directory->details($branch, $hours, $address);
        if ($hours && ($open || $hasDate || $hasTime)) {
            $windows = $this->directory->scheduled($branch, $date);
            if ($windows === null) {
                $result .= "\nPor ahora solo tengo el horario informado. No puedo confirmar la atención para ese momento.";
            } else {
                $result = $this->directory->details($branch, false, $address);
                $label = $date->format('d/m/Y');
                $ranges = array_map(fn ($window) => implode(' a ', $window), $windows);
                $result .= "\nHorario programado para el $label: " . ($ranges ? implode(', ', $ranges) . '.' : 'sin atención programada.');
                if ($time !== null && ($open || $hasTime)) {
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

        return $result;
    }

    private function product(string $message, string $normalized, ?Agencia $branch, array $memory, array $intents, string $indicator, bool $fromProductPrompt = false): array
    {
        $isBranchPick = $message === '' && $branch !== null;
        $order = in_array('pedido', $intents, true);
        $availability = in_array('disponibilidad', $intents, true);
        $priceRequested = in_array('precio', $intents, true);
        $allBranches = !$isBranchPick && (
            !empty($memory['pending_all_branches'])
            || (($availability || $priceRequested) && $this->isAllBranchesProductQuery($normalized))
        );
        $amountText = $this->language->normalize(preg_replace('/(?<=\d),(?=\d)/', '.', $message));
        if (preg_match('/\b(?:hasta|maximo|presupuesto de|(?:por )?menos de) (\d{1,5}(?:[.,]\d{1,2})?) ?(?:bs\b|bolivianos?\b)/', $amountText, $budget)) {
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
        if ($allBranches && !$product) {
            $message = $this->stripAllBranchesPhrase($this->language->normalize($message));
        }
        $contextReference = $allBranches || $branch || preg_match('/\b(el de|la de|ese|esa|otra|otro|ahi|precio|stock|cuanto cuesta)\b/', $normalized);
        $alternative = preg_match('/\bmas (barat[oa]|economic[oa]|pequen[oa]|chic[oa])\b/', $normalized);
        $smaller = (bool) preg_match('/\bmas (pequen[oa]|chic[oa])\b/', $normalized);
        if ($isBranchPick && !empty($memory['product_id'])) {
            $remembered = $this->catalog->find((int) $memory['product_id']);
            $matches = $remembered ? collect([$remembered]) : collect();
        } elseif ($alternative && isset($memory['product_id'])) {
            $reference = $this->catalog->find($memory['product_id']);
            if (!$branch && !$smaller) {
                return $this->result('¿En qué sucursal deseas comparar los precios?', $memory, 'waiting');
            }
            $matches = $reference ? $this->catalog->alternatives($reference, $branch, $smaller) : collect();
            if ($matches->isEmpty()) {
                return $this->result('Por ahora no encontré otra presentación autorizada que cumpla esa condición. El equipo puede ayudarte a revisarlo.', $memory);
            }
        } else {
            $rawMatches = $product ? collect([$product]) : $this->catalog->search($message);
            $matches = $product ? $rawMatches : $this->filterRejectedProducts($rawMatches, $normalized, $memory);
        }
        if (!$isBranchPick && !$fromProductPrompt && !$this->catalog->hasRestrictedMatch($message, true)) {
            if ($this->isReservationRequest($normalized)) {
                return $this->reservationMenuPlan($memory);
            }
            if ($this->isCommercialAssistanceRequest($normalized)) {
                return $this->commercialAssistanceMenuPlan($memory, $normalized);
            }
        }
        if ($matches->isEmpty() && isset($memory['product_id']) && ($message === '' || $this->catalog->isReference($message))) {
            $remembered = $this->catalog->find((int) $memory['product_id']);
            if ($remembered && $this->catalog->matchesRequestedFormAndGroup($message, $remembered)) {
                $matches = collect([$remembered]);
            }
        }
        if ($matches->isEmpty()) {
            if (!$choices && $this->catalog->isReference($message) && ($memory['pending'] ?? null) !== 'product') {
                $memory['pending'] = 'product';
                return $this->result('¿Qué producto estás buscando?', $memory, 'waiting');
            }
            if ($fromProductPrompt || $this->catalog->hasRestrictedMatch($message, true)) {
                return $this->handoff($memory, 'La consulta de producto necesita revisión del equipo', $branch?->id,
                    'El equipo puede orientarte sobre cómo continuar con tu consulta. La dejé pendiente para revisión.');
            }
            return $this->unenabledProductMenuPlan($memory);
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
            $qtyChoice = max(1, (int) ($memory['quantity'] ?? 1));
            $memory['product_choices'] = $matches->pluck('id')->all();
            $memory['pending'] = 'presentation';
            $memory['pending_availability'] = $availability;
            $memory['pending_price'] = $priceRequested;
            $memory['pending_promo'] = in_array('promociones', $intents, true);
            $memory['pending_all_branches'] = $allBranches;
            $memory['branch_explicit_for_choices'] = $branch !== null;
            if ($branch === null) {
                $memory['branch_id'] = null;
                $memory['branch_confirmed'] = false;
                unset($memory['product_id']);
            }
            $introText = $this->buildProductChoiceText($matches);
            $plan = $this->result($introText, $memory, 'waiting') + [
                'products' => $memory['product_choices'],
                'introduce' => false,
                'preserve_interactive' => true,
                'skip_ai_rewrite' => true,
            ];
            $plan['reply'][2] = $this->buildProductChoiceInteractive($matches, $qtyChoice);
            return $plan;
        }
        $product = $matches->first();
        if (($memory['product_id'] ?? null) !== $product->id && !isset($quantity[1])) {
            unset($memory['quantity']);
        }
        $memory['product_id'] = $product->id;
        $memory['product_choices'] = [];
        $memory['pending'] = null;
        unset($memory['branch_explicit_for_choices'], $memory['pending_all_branches']);
        if ($allBranches && !$order) {
            $qty = max(1, (int) ($memory['quantity'] ?? 1));
            $branchesWithStock = WhatsAppBranchDirectory::sortBranches(
                $this->directory->active()->filter(fn (Agencia $b) => $this->catalog->availability($product, $b, $qty) === true)
            );
            $only = $branchesWithStock->count() === 1 ? $branchesWithStock->first() : null;
            $memory['branch_id'] = $only?->id;
            $memory['branch_confirmed'] = $only !== null;
            $memory['price_without_branch'] = true;
            unset($memory['pending_availability'], $memory['pending_price']);
            $replyText = $this->formatAllBranchesProductText($product, $branchesWithStock, $priceRequested);

            return $this->result($replyText, $memory, $indicator) + [
                'products' => [$product->id],
                'introduce' => false,
                'skip_ai_rewrite' => true,
                'availability_directory' => true,
                'product_image' => $this->catalog->imageUrl($product),
                'product_image_name' => $this->catalog->imageFilename($product),
            ];
        }
        $askedPromo = in_array('promociones', $intents, true)
            || (bool) preg_match('/\b(promoci(?:on|ones)|promos?|ofertas?|descuentos?|rebajas?)\b/', $normalized);
        if (!$branch && ($order || $availability || $priceRequested)) {
            $quantity = max(1, (int) ($memory['quantity'] ?? 1));
            $activeBranches = $this->directory->active();
            $branchesWithStock = $activeBranches
                ->filter(fn (Agencia $b) => $this->catalog->availability($product, $b, $quantity) === true)
                ->values();

            if ($branchesWithStock->isEmpty() && $this->isConfirmedOutOfStockEverywhere($product, $quantity, $activeBranches)) {
                $memory['pending'] = null;
                $memory['branch_id'] = null;
                $memory['branch_confirmed'] = false;
                $memory['price_without_branch'] = true;
                unset($memory['pending_availability'], $memory['pending_price'], $memory['pending_promo']);

                return $this->result(
                    $this->formatOutOfStockProductText($product, $quantity, $priceRequested, $askedPromo),
                    $memory,
                    'automatic'
                ) + [
                    'products' => [$product->id],
                    'introduce' => false,
                    'skip_ai_rewrite' => true,
                    'product_image' => $this->catalog->imageUrl($product),
                    'product_image_name' => $this->catalog->imageFilename($product),
                ];
            }

            $memory['pending'] = 'product_branch';
            $memory['pending_availability'] = $availability;
            $memory['pending_price'] = $priceRequested || $askedPromo;
            $memory['pending_promo'] = $askedPromo;
            $memory['branch_id'] = null;
            $memory['branch_confirmed'] = false;

            $interactive = $this->buildProductBranchInteractive($product, $branchesWithStock, $priceRequested || $askedPromo);

            $introText = "¡Con gusto! Encontré *$product->nombre*. ¿En qué sucursal deseas consultar su disponibilidad" . ($priceRequested ? ', precio' : '') . ' y dirección?';
            if ($askedPromo && ($pricingInfo = $this->catalog->pricingDetails($product))) {
                if (!empty($pricingInfo['tiene_descuento'])) {
                    $pctStr = rtrim(rtrim(number_format($pricingInfo['porcentaje'], 2, ',', '.'), '0'), ',');
                    $promoTag = !empty($pricingInfo['promocion']) ? " (*{$pricingInfo['promocion']}*)" : '';
                    $introText = "¡Sí! 😊 *{$product->nombre}* cuenta con *{$pctStr}% de descuento*{$promoTag}: de Bs {$pricingInfo['precio_normal_bs']} queda en *Bs {$pricingInfo['precio_final_bs']}*.\n\n¿En qué sucursal deseas consultar su disponibilidad y dirección?";
                } else {
                    $introText = "Encontré *{$product->nombre}* (precio en sucursal *Bs {$pricingInfo['precio_final_bs']}*, sin descuento promocional adicional en este momento).\n\n¿En qué sucursal deseas consultar su disponibilidad y dirección?";
                }
            }

            $plan = $this->result(
                $introText,
                $memory,
                'waiting'
            ) + [
                'products' => [$product->id],
                'preserve_interactive' => true,
                'skip_ai_rewrite' => $askedPromo,
                'stock_branch_count' => $branchesWithStock->count(),
                'stock_product_name' => $product->nombre,
                'select_branch_for_order' => $order,
                'introduce' => false,
                'product_image' => $this->catalog->imageUrl($product),
                'product_image_name' => $this->catalog->imageFilename($product),
            ];
            if ($interactive) {
                $plan['reply'][2] = $interactive;
            }
            return $plan;
        }
        if ($order) {
            return $this->handoff($memory, 'Solicitud sobre un producto autorizado, pendiente de revisión', null);
        }
        $lines = ['producto' => "*$product->nombre*"];
        $branchProse = $branch ? WhatsAppBranchDirectory::proseName($branch) : null;
        if ($branch) {
            $lines['sucursal'] = "Sucursal: {$branchProse}.";
            if (trim((string) $branch->direccion) !== '') {
                $lines['direccion'] = 'Dirección: ' . trim((string) $branch->direccion) . '.';
            }
        }
        if ($availability) {
            $quantity = $memory['quantity'] ?? 1;
            $confirmed = $this->catalog->availability($product, $branch, $quantity);
            $lines['existencias'] = match ($confirmed) {
                true => $quantity > 1 ? "El inventario indica disponibilidad para $quantity unidades." : 'El inventario indica disponibilidad.',
                false => $quantity > 1 ? 'El inventario no indica disponibilidad para esa cantidad.' : 'El inventario no indica disponibilidad.',
                null => 'Por ahora no puedo confirmar la disponibilidad.',
            };
            if ($confirmed === false) {
                $other = $this->availableBranches($product, $quantity, $branch->id);
                if ($other->isNotEmpty()) {
                    $lines['otras_sucursales'] = 'Disponible según inventario en ' . $other->implode(', ') . '.';
                }
            }
        }
        $pricingInfo = ($priceRequested && $branch) ? $this->catalog->pricingDetails($product, $branch) : null;
        if ($priceRequested) {
            $price = $pricingInfo['precio_final_bs'] ?? $this->catalog->price($product, $branch);
            $lines['precio'] = $price ? "Precio en sucursal: Bs $price." : 'El precio se puede consultar con el equipo.';
            if ($askedPromo && $branch) {
                $promotion = $pricingInfo['promocion'] ?? $this->catalog->promotion($product, $branch);
                $lines['promocion'] = $promotion ? "Promoción aplicable: $promotion." : 'Por ahora no tengo una promoción aplicable confirmada.';
            }
        }
        $isInteractivePick = $isBranchPick || ($message === '1' && $normalized === '1');
        if ($isInteractivePick && $branch) {
            $niceLines = ["¡Con gusto! 😊 Te confirmo los datos de *{$product->nombre}* en *{$branchProse}*:"];
            if (isset($lines['existencias'])) {
                $friendlyStock = match ($confirmed ?? null) {
                    true => ($quantity ?? 1) > 1
                        ? "¡Sí, contamos con disponibilidad para {$quantity} unidades!"
                        : '¡Sí, contamos con disponibilidad en esta sucursal!',
                    false => 'Por el momento no contamos con disponibilidad en esta sucursal.',
                    default => $lines['existencias'],
                };
                $niceLines[] = "• *Disponibilidad:* {$friendlyStock}";
            }
            if (!empty($lines['otras_sucursales'])) {
                $niceLines[] = "• *Alternativas:* {$lines['otras_sucursales']}";
            }
            if (trim((string) $branch->direccion) !== '') {
                $niceLines[] = '• *Dirección:* ' . trim((string) $branch->direccion);
            }
            if ($pricingInfo && !empty($pricingInfo['tiene_descuento'])) {
                $pctStr = rtrim(rtrim(number_format($pricingInfo['porcentaje'], 2, ',', '.'), '0'), ',');
                $promoNote = !empty($pricingInfo['promocion']) ? " · {$pricingInfo['promocion']}" : '';
                $niceLines[] = "• *Precio con {$pctStr}% dto.:* *Bs {$pricingInfo['precio_final_bs']}* (antes Bs {$pricingInfo['precio_normal_bs']}{$promoNote})";
            } elseif (isset($lines['precio'])) {
                $niceLines[] = "• *Precio:* " . str_replace('Precio en sucursal: ', '', $lines['precio']);
            }
            unset($memory['pending_availability'], $memory['pending_price'], $memory['pending_promo']);
            return $this->result(implode("\n", $niceLines), $memory, $indicator) + [
                'products' => [$product->id],
                'introduce' => false,
                'product_image' => $this->catalog->imageUrl($product),
                'product_image_name' => $this->catalog->imageFilename($product),
                'ai_facts' => ['producto' => "Producto: $product->nombre."] + $lines,
            ];
        }
        unset($memory['pending_availability'], $memory['pending_price'], $memory['pending_promo']);
        return $this->result(implode("\n", $lines), $memory, $indicator) + [
            'products' => [$product->id],
            'product_image' => $this->catalog->imageUrl($product),
            'product_image_name' => $this->catalog->imageFilename($product),
            'ai_facts' => ['producto' => "Producto: $product->nombre."] + $lines,
        ];
    }

    public function greetingSuggestionsPlan(array $memory): array
    {
        $text = "¡Hola! 😊 Qué gusto saludarte, bienvenido a *Farmacias Santidad Divina*.\n¿En qué podemos ayudarte?";
        $interactive = [
            'type' => 'list',
            'body' => ['text' => $text],
            'action' => [
                'button' => 'Ver sugerencias',
                'sections' => [[
                    'title' => 'Sugerencias rápidas',
                    'rows' => [
                        [
                            'id' => 'support:greet:branches',
                            'title' => 'Ver sucursales',
                            'description' => 'Ubicaciones y direcciones de nuestras sucursales',
                        ],
                        [
                            'id' => 'support:greet:hours',
                            'title' => 'Horarios de atención',
                            'description' => 'Sucursales abiertas ahora, horarios y feriados',
                        ],
                        [
                            'id' => 'support:greet:products',
                            'title' => 'Consultar productos',
                            'description' => 'Disponibilidad y precio de productos autorizados',
                        ],
                        [
                            'id' => 'support:greet:complaints',
                            'title' => 'Reclamos',
                            'description' => 'Registrar un reclamo o hablar con el equipo',
                        ],
                    ],
                ]],
            ],
        ];
        $plan = $this->result($text, $memory, 'automatic') + [
            'introduce' => false,
            'preserve_interactive' => true,
            'ai_facts' => ['identidad' => 'Te atiende Farmacias Santidad Divina.'],
        ];
        $plan['reply'][2] = $interactive;

        return $plan;
    }

    public function isReservationRequest(string $normalized): bool
    {
        return (bool) preg_match('/\b(reserv(?:a|as|ar|o|amos|arlo|arla|arlos|arlas)?|apartar|apartado|separar(?:me|lo|la)?)\b/', $normalized);
    }

    public function isCommercialAssistanceRequest(string $normalized): bool
    {
        return (bool) preg_match(
            '/\b(devoluci(?:on|ones)|devolver|cambiar\s+(?:un|el|mi)\s+(?:producto|medicamento)|(?:al\s+)?por\s+mayor|cotizaci(?:on|ones)|cotizar|convenios?|licita\w*|institucional\w*|vacantes?|empleo|trabajo|curriculum|postular)\b/',
            $normalized
        );
    }

    public function commercialAssistanceMenuPlan(array $memory, string $normalized): array
    {
        if (preg_match('/\b(devoluci(?:on|ones)|devolver|cambiar)\b/', $normalized)) {
            return $this->productOptionsMenuPlan(
                $memory,
                "Para consultas sobre cambios o devoluciones y revisar el detalle de tu compra de forma personalizada, podemos derivarte con un Profesional Farmacéutico.\n\nElige una opción para continuar:",
                'Para cambios o devoluciones podemos derivarte con un Profesional Farmacéutico. Elige una opción:'
            );
        }
        if (preg_match('/\b(por\s+mayor|cotiza\w*|convenios?|licita\w*|institucional\w*)\b/', $normalized)) {
            return $this->productOptionsMenuPlan(
                $memory,
                "Para cotizaciones, compras al por mayor o atención institucional personalizada, podemos comunicarte con un Profesional Farmacéutico o miembro de nuestro equipo.\n\nElige una opción para continuar:",
                'Para cotizaciones o compras por mayor ofrecemos atención personalizada. Elige una opción:'
            );
        }

        return $this->productOptionsMenuPlan(
            $memory,
            "Para este tipo de consultas administrativas o personalizadas, podemos comunicarte con nuestro equipo.\n\nElige una opción para continuar:",
            'Para consultas personalizadas podemos comunicarte con nuestro equipo. Elige una opción:'
        );
    }

    public function reservationMenuPlan(array $memory): array
    {
        return $this->productOptionsMenuPlan(
            $memory,
            "Por este canal automatizado no gestionamos reservas directas de productos. Para este tipo de solicitudes y brindarte una atención personalizada según disponibilidad en sucursal, podemos derivarte con un Profesional Farmacéutico.\n\nElige una opción para continuar:",
            'Para gestionar reservas y brindarte atención personalizada, podemos derivarte con un Profesional Farmacéutico. Elige una opción:'
        );
    }

    public function unenabledProductMenuPlan(array $memory): array
    {
        return $this->productOptionsMenuPlan(
            $memory,
            "Por el momento no tenemos habilitada la respuesta automática para esa presentación o producto específico 😊. Si deseas, elige *Profesional Farmacéutico* aquí abajo para confirmarte su disponibilidad o alternativas en sucursal:\n\nElige una opción para continuar:",
            'Por el momento no tenemos habilitada la respuesta automática para este producto. Elige una opción:'
        );
    }

    public function filterRejectedProducts(Collection $matches, string $normalizedQuery, array $memory): Collection
    {
        $rejectedIds = array_map('intval', $memory['rejected_product_ids'] ?? []);
        if (!$rejectedIds || $matches->isEmpty()) {
            return $matches;
        }
        $queryWords = array_values(array_filter(preg_split('/[^a-z0-9]+/', $normalizedQuery), fn ($w) => strlen($w) >= 3));

        return $matches->filter(function (Product $candidate) use ($rejectedIds, $queryWords) {
            if (!in_array((int) $candidate->id, $rejectedIds, true)) {
                return true;
            }
            $candWords = array_values(array_filter(
                preg_split('/[^a-z0-9]+/', $this->language->normalize((string) $candidate->nombre)),
                fn ($w) => strlen($w) >= 3
            ));
            return count(array_intersect($queryWords, $candWords)) >= min(3, max(2, count($candWords)));
        })->values();
    }

    public function handleProductRejection(string $cleanMessage, string $normalized, array $memory): ?array
    {
        if (!WhatsAppIntentDetector::isProductRejectionText($normalized)) {
            return null;
        }
        $rejectedId = (int) ($memory['product_id'] ?? 0);
        $rejectedChoices = array_map('intval', $memory['product_choices'] ?? []);
        $excludedIds = array_values(array_unique(array_filter([
            ...array_map('intval', $memory['rejected_product_ids'] ?? []),
            $rejectedId,
            ...$rejectedChoices,
        ])));
        $memory['rejected_product_ids'] = array_slice($excludedIds, -10);
        $rejectedProduct = $rejectedId > 0 ? $this->catalog->find($rejectedId) : null;

        $afterRejection = WhatsAppIntentDetector::stripProductRejectionPhrase($normalized);
        if ($afterRejection !== '') {
            $newMatches = $this->catalog->search($afterRejection)
                ->reject(fn (Product $p) => in_array((int) $p->id, $excludedIds, true))
                ->values();
            if ($newMatches->isNotEmpty()) {
                unset($memory['product_id'], $memory['quantity'], $memory['budget']);
                $memory['product_choices'] = [];
                $memory['branch_id'] = null;
                $memory['branch_confirmed'] = false;
                $memory['pending'] = null;

                return ['re_search' => $afterRejection, 'memory' => $memory];
            }
        }

        $remainingTerms = $afterRejection !== '' ? $this->catalog->searchTerms($afterRejection) : [];
        if ($remainingTerms === [] && $rejectedProduct && empty($rejectedChoices)) {
            $siblings = $this->catalog->relatedPresentations($rejectedProduct, $excludedIds);
            if ($siblings->isNotEmpty()) {
                unset($memory['product_id'], $memory['quantity']);
                $memory['branch_id'] = null;
                $memory['branch_confirmed'] = false;
                $memory['product_choices'] = $siblings->pluck('id')->all();
                $memory['pending'] = 'presentation';
                $memory['pending_availability'] = true;
                $text = "¡Entendido, disculpa la confusión! 😊 Descartamos *{$rejectedProduct->nombre}*.\n\nTambién contamos con estas otras opciones disponibles; elige la que buscas o escríbeme el nombre exacto del producto:";
                $plan = $this->result($text, $memory, 'waiting') + [
                    'products' => $memory['product_choices'],
                    'introduce' => false,
                ];
                $plan['reply'][2] = $this->buildProductChoiceInteractive($siblings);

                return ['plan' => $plan];
            }
        }

        unset($memory['product_id'], $memory['quantity']);
        $memory['product_choices'] = [];
        $memory['branch_id'] = null;
        $memory['branch_confirmed'] = false;
        $discardedNote = $rejectedProduct ? "Descartamos *{$rejectedProduct->nombre}*." : 'Descartamos esa opción.';
        $text = $remainingTerms !== []
            ? "¡Entendido, disculpa la confusión! 😊 {$discardedNote} Esa presentación específica no me figura habilitada de forma automática, pero podemos derivarte con un *Profesional Farmacéutico* para verificarla en sucursal (o escríbeme si buscas otro producto):\n\nElige una opción o escribe el nombre del producto:"
            : "¡Entendido, disculpa la confusión! 😊 {$discardedNote}\n\nPor favor escríbeme con más detalle el nombre, marca o presentación del producto que buscas (por ejemplo en jarabe, sobres o cápsulas), o elige *Profesional Farmacéutico* aquí abajo para ayudarte personalmente:";
        $bodyText = $remainingTerms !== []
            ? 'Esa presentación requiere atención personalizada con un Profesional Farmacéutico. Elige una opción o escribe otro producto:'
            : 'Escríbeme el nombre exacto del producto que buscas o elige una opción de atención:';
        $plan = $this->productOptionsMenuPlan($memory, $text, $bodyText);
        $plan['context']['pending'] = 'product';

        return ['plan' => $plan];
    }

    private function productOptionsMenuPlan(array $memory, string $text, string $bodyText): array
    {
        $memory['pending'] = null;
        $interactive = [
            'type' => 'list',
            'body' => ['text' => $bodyText],
            'action' => [
                'button' => 'Elegir opción',
                'sections' => [[
                    'title' => 'Opciones de atención',
                    'rows' => [
                        [
                            'id' => 'support:product:pharmacist',
                            'title' => 'Profesional Farmacéutico',
                            'description' => 'Deseo hablar con un Profesional Farmacéutico',
                        ],
                        [
                            'id' => 'support:product:branches',
                            'title' => 'Ver sucursales',
                            'description' => 'Consultar sucursales y direcciones',
                        ],
                        [
                            'id' => 'support:product:hours',
                            'title' => 'Ver horarios',
                            'description' => 'Consultar horarios de atención',
                        ],
                        [
                            'id' => 'support:product:promotions',
                            'title' => 'Ver promociones',
                            'description' => 'Ver promociones y descuentos vigentes',
                        ],
                    ],
                ]],
            ],
        ];
        $plan = $this->result($text, $memory, 'waiting') + ['introduce' => false];
        $plan['reply'][2] = $interactive;

        return $plan;
    }

    public function isAllBranchesProductQuery(string $normalized): bool
    {
        return (bool) preg_match(
            '/\b(todas las sucursales|en que sucursal(?:es)?|que sucursal(?:es)?|cual(?:es)? sucursal(?:es)?|alguna sucursal|(?:en )?donde (?:hay|tiene[ns]?|vende[ns]?|lo tiene[ns]?|la tiene[ns]?|encuentro|consigo))\b/',
            $normalized
        );
    }

    public function stripAllBranchesPhrase(string $normalized): string
    {
        return trim((string) preg_replace(
            '/\b(todas las sucursales|en que sucursal(?:es)?|que sucursal(?:es)?|cual(?:es)? sucursal(?:es)?|alguna sucursal|(?:en )?donde (?=hay|tiene[ns]?|vende[ns]?|lo tiene[ns]?|la tiene[ns]?|encuentro|consigo))\b/',
            '',
            $normalized
        ));
    }

    public function buildProductChoiceText(Collection $matches): string
    {
        $count = min(10, $matches->count());
        return "Encontré *{$count} presentaciones*.\n\n👇 Toca *Ver disponibilidad* y elige una presentación. También puedes escribir su nombre.";
    }

    public function isConfirmedOutOfStockEverywhere(Product $product, int $quantity = 1, ?Collection $activeBranches = null): bool
    {
        $branches = $activeBranches ?? $this->directory->active();
        if ($branches->isEmpty()) {
            return false;
        }
        $hasAnyConfirmedFalse = false;
        foreach ($branches as $b) {
            $avail = $this->catalog->availability($product, $b, $quantity);
            if ($avail === true) {
                return false;
            }
            if ($avail === false) {
                $hasAnyConfirmedFalse = true;
            }
        }

        return $hasAnyConfirmedFalse;
    }

    public function formatOutOfStockProductText(
        Product $product,
        int $quantity = 1,
        bool $priceRequested = false,
        bool $askedPromo = false
    ): string {
        if ($quantity > 1 && !$this->isConfirmedOutOfStockEverywhere($product, 1)) {
            return "Por el momento ninguna de nuestras sucursales cuenta con {$quantity} unidades disponibles de *{$product->nombre}*. 🙏\n\n¿Deseas consultar disponibilidad por una cantidad menor o revisar otro producto?";
        }

        $lines = [
            "Por el momento *{$product->nombre}* se encuentra sin stock disponible en nuestras sucursales. 🙏",
        ];

        if ($priceRequested || $askedPromo) {
            $pricingInfo = $this->catalog->pricingDetails($product);
            if (!empty($pricingInfo['precio_final_bs'])) {
                if ($askedPromo && !empty($pricingInfo['tiene_descuento'])) {
                    $pctStr = rtrim(rtrim(number_format($pricingInfo['porcentaje'], 2, ',', '.'), '0'), ',');
                    $promoTag = !empty($pricingInfo['promocion']) ? " (*{$pricingInfo['promocion']}*)" : '';
                    $lines[] = "💰 Precio referencial con *{$pctStr}% de descuento*{$promoTag}: *Bs {$pricingInfo['precio_final_bs']}* (antes Bs {$pricingInfo['precio_normal_bs']}).";
                } else {
                    $lines[] = "💰 Precio referencial: *Bs {$pricingInfo['precio_final_bs']}*.";
                }
            }
        }

        return implode("\n", $lines) . "\n\n¿Deseas consultar otra presentación o algún otro producto?";
    }

    public function formatAllBranchesProductText(Product $product, Collection $branchesWithStock, bool $priceRequested = false): string
    {
        $sorted = WhatsAppBranchDirectory::sortBranches($branchesWithStock);
        if ($sorted->isEmpty()) {
            return $this->formatOutOfStockProductText($product, 1, $priceRequested);
        }

        $count = $sorted->count();
        $header = $count === 1 ? '✅ *Disponible en 1 sucursal*' : "✅ *Disponible en {$count} sucursales*";
        $header .= "\n{$product->nombre}";

        if ($priceRequested) {
            $price = $this->catalog->pricingDetails($product)['precio_final_bs'] ?? null;
            if ($price) {
                $header .= "\n💰 Precio en sucursal: *Bs {$price}*";
            }
        }

        $blocks = $sorted->map(function (Agencia $b) {
            $name = WhatsAppBranchDirectory::proseName($b);
            $addr = trim((string) $b->direccion);
            $sched = $this->directory->briefSchedule($b);
            $lines = ["✅ *{$name}*"];
            if ($addr !== '') {
                $lines[] = "📍 {$addr}";
            }
            if ($sched !== null && $sched !== '') {
                $lines[] = "🕒 {$sched}";
            }
            return implode("\n", $lines);
        })->all();

        return $header . "\n\n" . implode("\n\n", $blocks);
    }

    public function productPriceOrMapFollowUp(string $message, array $memory): ?array
    {
        if (empty($memory['product_id'])) {
            return null;
        }
        $text = $this->language->normalize($message);
        $pricePattern = 'precios?|costo|cuanto (?:cuesta|vale|sale|esta|es)|a cuanto';
        $askingPrice = (bool) preg_match("/\b(?:$pricePattern)\b/", $text);
        $askingMap = (bool) preg_match('/\b(gps|google maps|mapa|ubicacion|direccion)\b/', $text);
        if (!$askingPrice && !$askingMap) {
            return null;
        }
        if (!$askingMap && !empty($memory['branch_confirmed']) && empty($memory['price_without_branch'])) {
            return null;
        }

        $matches = $this->directory->match($message, $this->directory->active(), false);
        if ($matches->count() > 1) {
            return null;
        }
        $branch = $matches->first();
        $remaining = $branch ? $this->directory->withoutBranch($message, $branch) : $text;
        $remaining = preg_replace("/\b(?:si|y|su|sus|el|la|de|del|por favor|me das|dame|pasa|pasame|quiero|cual es|en|ahi|alli|esa|ese|$pricePattern|gps|google maps|mapa|ubicacion|direccion)\b/", '', $remaining);
        if (trim($remaining, " .\t\n\r") !== '') {
            return null;
        }
        if (!$branch && preg_match('/\b(ahi|alli|esa|ese)\b/', $text) && !empty($memory['branch_confirmed'])) {
            $branch = $this->directory->active()->firstWhere('id', (int) $memory['branch_id']);
        }
        $product = $this->catalog->find((int) $memory['product_id']);
        if (!$product || (!$askingPrice && !$branch)) {
            return null;
        }

        $lines = [];
        if ($askingPrice) {
            $price = $this->catalog->pricingDetails($product, $branch)['precio_final_bs'] ?? null;
            $lines[] = $price ? "El precio de *{$product->nombre}* es *Bs {$price}*."
                : "El equipo puede confirmarte el precio de *{$product->nombre}*.";
        }
        if ($askingMap && $branch) {
            $lines[] = '*' . WhatsAppBranchDirectory::proseName($branch) . '*';
            if (trim((string) $branch->direccion) !== '') {
                $lines[] = "📍 Dirección: {$branch->direccion}";
            }
            $map = $this->directory->mapUrl($branch);
            $lines[] = $map ? "Google Maps: {$map}" : 'El enlace del mapa está por confirmar.';
        } elseif ($askingMap) {
            $lines[] = '¿De qué sucursal deseas la ubicación?';
        }

        $memory['intents'] = array_keys(array_filter(['precio' => $askingPrice, 'direccion' => $askingMap]));
        $memory['pending'] = $askingMap && !$branch ? 'branch' : null;
        $memory['unknown'] = 0;
        unset($memory['pending_price'], $memory['pending_price_confirmation'], $memory['price_without_branch'], $memory['pending_availability'], $memory['pending_all_branches']);
        if ($branch) {
            $memory['branch_id'] = $branch->id;
            $memory['branch_confirmed'] = true;
        }
        return $this->result(implode("\n", $lines), $memory) + ['introduce' => false, 'skip_ai_rewrite' => true];
    }

    public function buildProductChoiceInteractive(Collection $matches, int $quantity = 1): array
    {
        $items = $matches->values()->take(10);
        $activeBranches = $this->directory->active();
        $bodyText = $this->buildProductChoiceText($items);

        $rows = [];
        foreach ($items as $item) {
            $fullName = trim(preg_replace('/\s+/u', ' ', $item->nombre));
            $stockCount = $activeBranches
                ->filter(fn (Agencia $b) => $this->catalog->availability($item, $b, $quantity) === true)
                ->count();
            $outEverywhere = $stockCount === 0 && $this->isConfirmedOutOfStockEverywhere($item, $quantity, $activeBranches);

            $title = match (true) {
                $stockCount > 1 => "✅ En {$stockCount} sucursales",
                $stockCount === 1 => '✅ En 1 sucursal',
                $outEverywhere => 'Sin stock por ahora',
                default => 'Consultar stock',
            };
            $price = $this->catalog->pricingDetails($item)['precio_final_bs'] ?? null;
            $withPrice = $price ? "{$fullName} · Bs {$price}" : $fullName;
            $description = mb_strlen($withPrice) <= 72 ? $withPrice : mb_substr($fullName, 0, 72);

            $rows[] = [
                'id' => "support:prod:{$item->id}",
                'title' => $title,
                'description' => $description,
            ];
        }

        return [
            'type' => 'list',
            'body' => ['text' => $bodyText],
            'action' => [
                'button' => 'Ver disponibilidad',
                'sections' => [[
                    'title' => 'Opciones disponibles',
                    'rows' => $rows,
                ]],
            ],
        ];
    }

    public function buildProductBranchInteractive(Product $product, Collection $branchesWithStock, bool $priceRequested): ?array
    {
        $optionsBranches = WhatsAppBranchDirectory::sortBranches(
            $branchesWithStock->isNotEmpty() ? $branchesWithStock : $this->directory->active()
        );
        if ($optionsBranches->isEmpty()) {
            return null;
        }
        $hasConfirmedStock = $branchesWithStock->isNotEmpty();
        $rows = $optionsBranches->take(10)->map(function (Agencia $b) use ($branchesWithStock) {
            $prefix = $branchesWithStock->contains('id', $b->id) ? '✅ 📍 ' : '📍 ';
            return WhatsAppBranchDirectory::menuRow($b, $prefix);
        })->all();

        $sectionTitle = $hasConfirmedStock ? 'Sucursales con stock' : 'Elegir sucursal';
        $bodyText = 'Elige una sucursal para ver disponibilidad'
            . ($priceRequested ? ', precio' : '')
            . " y dirección de {$product->nombre}:";

        return [
            'type' => 'list',
            'body' => ['text' => mb_substr($bodyText, 0, 1024)],
            'action' => [
                'button' => 'Elegir sucursal',
                'sections' => [[
                    'title' => $sectionTitle,
                    'rows' => $rows,
                ]],
            ],
        ];
    }

    private function resolvePharmacistHandoff(Collection $branches, ?int $defaultBranch): array
    {
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
        $hhmm = $now->format('H:i');
        $isNightShift = $hhmm >= '22:00' || $hhmm < '08:00';
        if ($isNightShift) {
            $branch24h = $branches->first(function (Agencia $candidate) use ($now) {
                $windows = $this->directory->scheduled($candidate, $now);
                if ($windows !== null) {
                    sort($windows);
                    $end = '00:00';
                    foreach ($windows as [$start, $finish]) {
                        if ($start > $end) {
                            return false;
                        }
                        $end = max($end, $finish);
                    }
                    return $end === '24:00';
                }
                return (bool) preg_match('/\b24\s*(?:horas?|hrs?|h)\b/i', (string) $candidate->horario);
            });
            if ($branch24h) {
                $label24h = WhatsAppBranchDirectory::proseName($branch24h);
                return [
                    (int) $branch24h->id,
                    "Tu consulta está siendo derivada a un *Profesional Farmacéutico* de nuestra sucursal de atención las 24 horas (*{$label24h}*) para que puedas ser atendido en breve.",
                ];
            }
        }

        return [
            $defaultBranch,
            'Tu consulta está siendo derivada a un *Profesional Farmacéutico* para que puedas ser atendido en breve.',
        ];
    }

    private function availableBranches(Product $product, int $quantity, ?int $except = null): Collection
    {
        return $this->directory->active()
            ->filter(fn (Agencia $branch) => (int) $branch->id !== $except && $this->catalog->availability($product, $branch, $quantity) === true)
            ->map(fn (Agencia $branch) => WhatsAppBranchDirectory::proseName($branch))
            ->values();
    }

    private function result(string $text, array $memory, string $indicator = 'automatic'): array
    {
        return ['reply' => [$text, 'conversation'], 'context' => $memory, 'indicator' => $indicator, 'reason' => null, 'branch' => null];
    }

    private function handoff(array $memory, string $reason, ?int $branch, ?string $text = null): array
    {
        return ['reply' => [$text ?? '¡Con gusto! 😊 Enseguida te comunicamos con una persona de nuestro equipo para atenderte personalmente.', null],
            'context' => [], 'indicator' => 'human', 'reason' => $reason,
            'branch' => $branch];
    }
}
