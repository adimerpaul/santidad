<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Product;
use App\Models\SupportCase;
use Carbon\CarbonImmutable;

class WhatsAppAiToolkit
{
    public const ALLOWED_TOOLS = [
        'consultar_sucursales',
        'consultar_promociones',
        'consultar_productos',
        'consultar_servicios',
        'responder_directo',
        'derivar_humano',
    ];

    public function __construct(
        private WhatsAppConversation $conversation,
        private WhatsAppIntentDetector $language,
        private WhatsAppBranchDirectory $directory,
        private WhatsAppProductCatalog $catalog,
        private WhatsAppPromotions $promotions,
        private WhatsAppAiContext $context,
    ) {
    }

    /**
     * Executes controlled tools requested by the AI (or mapped from topics), returning:
     * - plan: deterministic fallback plan + updated case context
     * - tool_results: structured commercial facts for natural AI writing
     * - grounding: deterministic fact constraints for prose validation
     * - verified_facts: human-readable summary map for UI/backward compatibility
     * - resolved_topics: operational topics covered
     */
    public function run(
        SupportCase $case,
        string $rawMessage,
        ?string $choice = null,
        ?array $location = null,
        array $toolCalls = [],
        array $topics = [],
    ): array {
        $sanitized = $this->context->sanitize($rawMessage, $case->customer_name ?? null);
        $cleanMessage = $sanitized !== '' ? $sanitized : $rawMessage;
        $normalizedRaw = $this->language->normalize($cleanMessage);
        $localIntents = $this->language->detect($normalizedRaw);

        // 1. Normalize tool calls & topics
        $derivedTopics = $this->topicsFromCalls($toolCalls, $topics);
        $operationalTopics = array_values(array_intersect($derivedTopics, WhatsAppIntentDetector::OPERATIONAL));
        if (!array_intersect($localIntents, ['precio', 'promociones'])) {
            $operationalTopics = array_values(array_diff($operationalTopics, ['precio']));
        }

        // Hard safety / clinical / handoff check ALWAYS runs first before any AI tool.
        if (array_intersect($localIntents, ['urgencia', 'farmaceutica', 'manipulacion', 'queja', 'humano', 'seguimiento'])) {
            $plan = $this->conversation->plan($case, $cleanMessage, $choice, $location);
            return $this->package($plan, [], $this->emptyGrounding($sanitized), []);
        }

        if ($choice === null && $location === null
            && ($shipping = app(WhatsAppInterdepartmentalShipping::class)->plan($case, $rawMessage)) !== null) {
            return $this->package($shipping, ['derivacion' => 'atencion_humana'], $this->emptyGrounding($sanitized), []);
        }

        // Check if raw message or any AI search query targets a restricted/clinical item
        if ($choice === null && $this->catalog->hasRestrictedMatch($cleanMessage)) {
            $plan = $this->conversation->plan($case, $cleanMessage, $choice, $location);
            return $this->package($plan, [], $this->emptyGrounding($sanitized), []);
        }
        $expiredCtx = $case->whatsapp_context_expires_at?->isPast();
        $activeMemory = !$expiredCtx ? ($case->whatsapp_context ?? []) : [];
        if ($choice === null && $location === null
            && ($followUp = $this->conversation->productPriceOrMapFollowUp($cleanMessage, $activeMemory)) !== null) {
            return $this->package($followUp, [], $this->emptyGrounding($sanitized), $followUp['context']['intents']);
        }
        foreach ($toolCalls as $call) {
            $args = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            $searchArg = trim((string) ($args['busqueda'] ?? ''));
            if ($searchArg !== '') {
                $argIntents = $this->language->detect($searchArg);
                if (array_intersect($argIntents, ['urgencia', 'farmaceutica', 'manipulacion']) || $this->catalog->hasRestrictedMatch($searchArg)) {
                    $plan = $this->conversation->plan($case, $searchArg, $choice, $location);
                    return $this->package($plan, [], $this->emptyGrounding($sanitized), []);
                }
            }
            if (($call['name'] ?? '') === 'derivar_humano') {
                $branchArg = trim((string) ($args['sucursal'] ?? ''));
                $matched = $branchArg !== '' ? $this->directory->match($branchArg, $this->directory->active()) : collect();
                $branchId = $matched->count() === 1 ? (int) $matched->first()->id : null;
                $plan = [
                    'reply' => ['Tu consulta quedó pendiente para que una persona del equipo pueda continuar contigo.', null],
                    'context' => [],
                    'indicator' => 'human',
                    'reason' => mb_substr(trim((string) ($args['motivo'] ?? 'Derivación solicitada por el asistente')), 0, 95),
                    'branch' => $branchId,
                ];
                return $this->package($plan, ['derivacion' => 'atencion_humana'], $this->emptyGrounding($sanitized), []);
            }
        }

        // Explicit product rejection / correction ("no es ese", "ninguno de esos", "no es ese, busco otro")
        if ($choice === null && $location === null
            && (!empty($activeMemory['product_id']) || !empty($activeMemory['product_choices']))
            && WhatsAppIntentDetector::isProductRejectionText($normalizedRaw)
        ) {
            $rejectionOutcome = $this->conversation->handleProductRejection($cleanMessage, $normalizedRaw, $activeMemory);
            if (isset($rejectionOutcome['plan'])) {
                return $this->package($rejectionOutcome['plan'], [], $this->emptyGrounding($sanitized), $operationalTopics);
            }
            if (isset($rejectionOutcome['re_search'])) {
                $case->whatsapp_context = $rejectionOutcome['memory'];
                $case->whatsapp_context_expires_at = now()->addMinutes(30);
                $cleanMessage = $rejectionOutcome['re_search'];
                $normalizedRaw = $this->language->normalize($cleanMessage);
                $localIntents = $this->language->detect($normalizedRaw);
                foreach ($toolCalls as &$tc) {
                    if (($tc['name'] ?? '') === 'consultar_productos' && is_array($tc['arguments'] ?? null)) {
                        $tc['arguments']['busqueda'] = $cleanMessage;
                    }
                }
                unset($tc);
            }
        }

        // Explicit reservation/hold or commercial assistance inquiries get dedicated personalized guidance + the 4-option interactive menu
        if ($choice === null && $location === null
            && !array_intersect($localIntents, ['horario', 'abierta', 'direccion', 'sucursales', 'cercana', 'promociones', 'delivery', 'pagos'])
        ) {
            if ($this->conversation->isReservationRequest($normalizedRaw)) {
                $expired = $case->whatsapp_context_expires_at?->isPast();
                $memory = !$expired ? ($case->whatsapp_context ?? []) : [];
                return $this->package($this->conversation->reservationMenuPlan($memory), [], $this->emptyGrounding($sanitized), $operationalTopics);
            }
            if ($this->conversation->isCommercialAssistanceRequest($normalizedRaw)) {
                $expired = $case->whatsapp_context_expires_at?->isPast();
                $memory = !$expired ? ($case->whatsapp_context ?? []) : [];
                return $this->package($this->conversation->commercialAssistanceMenuPlan($memory, $normalizedRaw), [], $this->emptyGrounding($sanitized), $operationalTopics);
            }
        }

        // 2. Interactive choice / GPS location or legacy topic-only fallback use deterministic conversation routing;
        // structured AI tool_calls execute directly against verified Laravel models without passing through regex re-routing!
        $hasDirectTools = $choice === null && $location === null && collect($toolCalls)->contains(
            fn ($c) => in_array($c['name'] ?? '', ['consultar_productos', 'consultar_sucursales', 'consultar_promociones', 'consultar_servicios'], true)
        );
        $plan = $hasDirectTools
            ? $this->executeDirectToolCalls($case, $cleanMessage, $normalizedRaw, $localIntents, $toolCalls, $operationalTopics)
            : $this->conversation->plan($case, $cleanMessage, $choice, $location, $operationalTopics ?: null);

        if (!$plan || ($plan['indicator'] ?? null) === 'human' || (!empty($plan['reply'][2]) && empty($plan['preserve_interactive']))) {
            return $this->package($plan, [], $this->emptyGrounding($sanitized), $operationalTopics);
        }

        // 3. Build rich structured JSON facts + grounding rules directly from verified models
        $toolResults = $this->buildStructuredResults($case, $cleanMessage, $plan, $toolCalls, $operationalTopics);
        $grounding = $this->buildGrounding($toolResults, $sanitized);
        $verifiedSummary = $this->buildHumanReadableSummary($toolResults, $plan);

        return $this->package($plan, $toolResults, $grounding, $operationalTopics, $verifiedSummary);
    }

    public function courtesyGrounding(string $sanitizedQuery = ''): array
    {
        return $this->emptyGrounding($sanitizedQuery);
    }

    private function package(?array $plan, array $toolResults, array $grounding, array $topics, ?array $verifiedSummary = null): array
    {
        $isHuman = !$plan || ($plan['indicator'] ?? null) === 'human';
        $isInteractive = (!empty($plan['reply'][2]) && empty($plan['preserve_interactive'])) || !empty($plan['skip_ai_rewrite']);
        $legacyFacts = WhatsAppAiDraft::facts($plan);

        return [
            'plan' => $plan,
            'handoff' => $isHuman,
            'can_write' => !$isHuman && !$isInteractive,
            'tool_results' => $toolResults,
            'grounding' => $grounding,
            'verified_facts' => $legacyFacts,
            'facts_summary' => $verifiedSummary ?: $legacyFacts,
            'facts' => $plan['reply'][0] ?? 'Está disponible el menú de atención.',
            'phrases' => WhatsAppAiDraft::PHRASES,
            'indicator' => $plan['indicator'] ?? 'automatic',
            'resolved_topics' => $topics,
        ];
    }

    private function topicsFromCalls(array $toolCalls, array $topics): array
    {
        $resolved = $topics;
        foreach ($toolCalls as $call) {
            $name = (string) ($call['name'] ?? '');
            $args = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];
            switch ($name) {
                case 'consultar_sucursales':
                    $asksOpen = !empty($args['solo_abiertas']) || !empty($args['hora']);
                    $asksHours = !empty($args['solo_24_horas']) || !empty($args['fecha']) || !empty($args['incluir_horario']);
                    $asksAddress = !empty($args['incluir_direccion']);
                    if ($asksOpen) {
                        $resolved[] = 'abierta';
                    }
                    if ($asksHours || (!$asksOpen && !$asksAddress)) {
                        $resolved[] = 'horario';
                    }
                    if ($asksAddress || (!$asksOpen && !$asksHours && empty($args['sucursal']))) {
                        $resolved[] = 'direccion';
                    }
                    break;
                case 'consultar_promociones':
                    $resolved[] = 'promociones';
                    break;
                case 'consultar_productos':
                    $resolved[] = 'disponibilidad';
                    if (isset($args['presupuesto_max_bs']) || !empty($args['incluir_precio']) || ($args['alternativa'] ?? '') === 'mas_barato') {
                        $resolved[] = 'precio';
                    }
                    break;
                case 'consultar_servicios':
                    $tipo = (string) ($args['tipo'] ?? 'todos');
                    if (in_array($tipo, ['delivery', 'todos'], true)) {
                        $resolved[] = 'delivery';
                    }
                    if (in_array($tipo, ['pagos', 'todos'], true)) {
                        $resolved[] = 'pagos';
                    }
                    break;
            }
        }

        return array_values(array_unique($resolved));
    }

    private function executeDirectToolCalls(
        SupportCase $case,
        string $cleanMessage,
        string $normalizedRaw,
        array $localIntents,
        array $toolCalls,
        array $operationalTopics,
    ): array {
        $expired = $case->whatsapp_context_expires_at?->isPast();
        $memory = !$expired ? ($case->whatsapp_context ?? []) : [];
        unset($memory['price_without_branch'], $memory['pending_price_confirmation']);
        $branches = $this->directory->active();
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);

        $fallbackParts = [];
        $indicator = 'automatic';
        $step = 'conversation';
        $interactive = null;
        $preserveInteractive = false;
        $skipAiRewrite = false;
        $availabilityDirectory = false;
        $products = [];
        $productImage = null;
        $productImageName = null;
        $aiPromotions = null;
        $explicitIntents = [];
        $hasProductCall = collect($toolCalls)->contains(fn ($c) => ($c['name'] ?? '') === 'consultar_productos');

        foreach ($toolCalls as $call) {
            $name = (string) ($call['name'] ?? '');
            $args = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];

            if ($name === 'consultar_productos') {
                $res = $this->runProductTool($cleanMessage, $normalizedRaw, $localIntents, $args, $branches, $memory);
                if (!empty($res['handoff'])) {
                    return $res['plan'];
                }
                $memory = $res['memory'];
                $products = array_values(array_unique([...$products, ...($res['products'] ?? [])]));
                $productImage = $res['product_image'] ?? $productImage;
                $productImageName = $res['product_image_name'] ?? $productImageName;
                if (!empty($res['interactive'])) {
                    $interactive = $res['interactive'];
                    $preserveInteractive = true;
                }
                if (!empty($res['skip_ai_rewrite'])) {
                    $skipAiRewrite = true;
                }
                $availabilityDirectory = $availabilityDirectory || !empty($res['availability_directory']);
                if (($res['indicator'] ?? 'automatic') === 'waiting') {
                    $indicator = 'waiting';
                }
                $fallbackParts[] = $res['text'];
                $explicitIntents = array_merge($explicitIntents, $res['intents'] ?? ['disponibilidad']);
            } elseif ($name === 'consultar_sucursales') {
                $res = $this->runBranchTool($cleanMessage, $normalizedRaw, $args, $branches, $now, $memory);
                $memory = $res['memory'];
                if (($res['indicator'] ?? 'automatic') === 'waiting' && $indicator !== 'waiting') {
                    $indicator = 'waiting';
                }
                $fallbackParts[] = $res['text'];
                $explicitIntents = array_merge($explicitIntents, $res['intents'] ?? ['horario']);
            } elseif ($name === 'consultar_promociones') {
                $branch = $this->resolveToolBranch($cleanMessage, $normalizedRaw, $args, $branches, $memory, true);
                $cleanPromoMsg = $branch ? $this->directory->withoutBranch($cleanMessage, $branch) : $cleanMessage;
                if (!$hasProductCall && ($this->catalog->search($cleanPromoMsg)->isNotEmpty() || $this->catalog->hasRestrictedMatch($cleanPromoMsg))) {
                    $res = $this->runProductTool(
                        $cleanMessage,
                        $normalizedRaw,
                        array_values(array_unique([...$localIntents, 'disponibilidad', 'precio', 'promociones'])),
                        ['busqueda' => $cleanPromoMsg, 'incluir_precio' => true],
                        $branches,
                        $memory
                    );
                    if (!empty($res['handoff'])) {
                        return $res['plan'];
                    }
                    $memory = $res['memory'];
                    $products = array_values(array_unique([...$products, ...($res['products'] ?? [])]));
                    $productImage = $res['product_image'] ?? $productImage;
                    $productImageName = $res['product_image_name'] ?? $productImageName;
                    if (!empty($res['interactive'])) {
                        $interactive = $res['interactive'];
                        $preserveInteractive = true;
                    }
                    if (!empty($res['skip_ai_rewrite'])) {
                        $skipAiRewrite = true;
                    }
                    $availabilityDirectory = $availabilityDirectory || !empty($res['availability_directory']);
                    if (($res['indicator'] ?? 'automatic') === 'waiting') {
                        $indicator = 'waiting';
                    }
                    $fallbackParts[] = $res['text'];
                    $explicitIntents = array_merge($explicitIntents, $res['intents'] ?? ['disponibilidad', 'precio', 'promociones']);
                } else {
                    if (!$hasProductCall && !preg_match('/\b(ese|esa|este|esta)\b/', $normalizedRaw)) {
                        unset($memory['product_id'], $memory['product_choices'], $memory['branch_explicit_for_choices'], $memory['pending_promo']);
                        $memory['pending'] = null;
                    }
                    $promoQuery = trim((string) ($args['busqueda'] ?? '')) ?: $cleanPromoMsg;
                    $promo = $this->promotions->formatReply($branch, $promoQuery);
                    $aiPromotions = $promo['promotions'];
                    $fallbackParts[] = $promo['text'];
                    $explicitIntents[] = 'promociones';
                }
            } elseif ($name === 'consultar_servicios') {
                $tipo = (string) ($args['tipo'] ?? 'todos');
                $asksInvoice = $tipo === 'facturacion' || (bool) preg_match('/\b(factura[sn]?|nit)\b/', $normalizedRaw);
                $serviceList = $tipo === 'delivery'
                    ? ['delivery']
                    : (in_array($tipo, ['pagos', 'facturacion'], true) ? ['pagos'] : ['delivery', 'pagos']);
                foreach ($serviceList as $srv) {
                    if ($srv === 'pagos' && $asksInvoice) {
                        $fallbackParts[] = '¡Claro! 😊 Emitimos factura en todas nuestras sucursales; solo indícanos tu NIT o CI y razón social al momento de tu compra.';
                        if ($tipo === 'facturacion') {
                            $explicitIntents[] = 'pagos';
                            continue;
                        }
                    }
                    $info = trim((string) config("services.whatsapp_webhook.public_$srv"));
                    $fallbackParts[] = $info !== '' ? $info : match ($srv) {
                        'delivery' => 'La disponibilidad y tarifa de envío a domicilio dependen de tu ubicación en Oruro; nuestro equipo puede confirmarlo para tu zona.',
                        'pagos' => 'En nuestras sucursales puedes pagar en efectivo o mediante código QR; para otros medios específicos, el equipo te confirma al instante.',
                    };
                    $explicitIntents[] = $srv;
                }
            }
        }

        $memory['intents'] = array_values(array_unique($explicitIntents ?: $operationalTopics));
        $memory['unknown'] = 0;
        if (($memory['pending'] ?? null) === 'time') {
            $step = 'conversation';
        }

        return [
            'reply' => [implode("\n\n", array_filter($fallbackParts)) ?: '¿En qué podemos ayudarte?', $step, $interactive, []],
            'context' => $memory,
            'ai_context' => $memory,
            'indicator' => $indicator,
            'introduce' => false,
            'products' => $products,
            'preserve_interactive' => $preserveInteractive,
            'skip_ai_rewrite' => $skipAiRewrite,
            'availability_directory' => $availabilityDirectory,
            'product_image' => $productImage,
            'product_image_name' => $productImageName,
            ...($aiPromotions !== null ? ['ai_promotions' => $aiPromotions] : []),
        ];
    }

    private function runProductTool(
        string $cleanMessage,
        string $normalizedRaw,
        array $localIntents,
        array $args,
        \Illuminate\Support\Collection $branches,
        array $memory,
    ): array {
        $askAllBranches = !empty($memory['pending_all_branches'])
            || $this->conversation->isAllBranchesProductQuery($normalizedRaw);
        $branch = $askAllBranches ? null : $this->resolveProductBranch($cleanMessage, $normalizedRaw, $args, $branches, $memory);

        if (isset($args['cantidad']) && is_numeric($args['cantidad']) && (int) $args['cantidad'] >= 1) {
            $memory['quantity'] = (int) $args['cantidad'];
        } elseif (preg_match('/\b(\d{1,4}|una|uno|dos|tres|cuatro|cinco)\s*(unidades?|piezas?)\b/', $normalizedRaw, $qtyMatch)) {
            $nums = ['una' => 1, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5];
            $memory['quantity'] = max(1, $nums[$qtyMatch[1]] ?? (int) $qtyMatch[1]);
        }

        if (isset($args['presupuesto_max_bs']) && is_numeric($args['presupuesto_max_bs'])) {
            $memory['budget'] = (float) $args['presupuesto_max_bs'];
        } elseif (preg_match('/\b(?:hasta|maximo|presupuesto de|(?:por )?menos de)\s*(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\b|bolivianos?\b)/', $normalizedRaw, $budgetMatch)) {
            $memory['budget'] = (float) str_replace(',', '.', $budgetMatch[1]);
        } elseif (empty($memory['pending']) && !preg_match('/\b(ese|esa|precio|mas barato)\b/', $normalizedRaw)) {
            unset($memory['budget']);
        }

        $matches = $this->resolveProductMatches($cleanMessage, $normalizedRaw, $args, $branch, $memory);
        if ($matches === null) {
            $searchText = trim((string) ($args['busqueda'] ?? '')) ?: $cleanMessage;
            if ($this->catalog->hasRestrictedMatch($searchText, true)) {
                return [
                    'handoff' => true,
                    'plan' => [
                        'reply' => ['El equipo puede orientarte sobre cómo continuar con tu consulta. La dejé pendiente para revisión.', null],
                        'context' => $memory,
                        'indicator' => 'human',
                        'reason' => 'La consulta de producto necesita revisión del equipo',
                        'branch' => null,
                    ],
                ];
            }
            return [
                'handoff' => true,
                'plan' => $this->conversation->unenabledProductMenuPlan($memory),
            ];
        }
        if ($matches->isEmpty()) {
            $memory['pending'] = 'product';
            $askedPrice = in_array('precio', $localIntents, true);
            return [
                'memory' => $memory,
                'indicator' => 'waiting',
                'text' => $askedPrice
                    ? 'Con gusto te confirmo el precio. ¿Qué producto estás buscando?'
                    : '¿Qué producto estás buscando?',
                'intents' => $askedPrice ? ['producto', 'precio'] : ['producto'],
            ];
        }

        if ($matches->count() > 1) {
            $explicitBranchInMsg = $branch !== null && (
                $this->directory->match($cleanMessage, $branches)->isNotEmpty()
                || $this->branchHintInMessage($normalizedRaw, $branch)
                || (bool) preg_match('/\b(ahi|alli|esa|ese|misma|mismo|sucursal)\b/', $normalizedRaw)
            );
            $pendingPrice = (bool) array_intersect($localIntents, ['precio', 'promociones']);
            $qtyChoice = max(1, (int) ($memory['quantity'] ?? 1));
            $memory['product_choices'] = $matches->pluck('id')->all();
            $memory['pending'] = 'presentation';
            $memory['pending_availability'] = true;
            $memory['pending_price'] = $pendingPrice;
            $memory['pending_promo'] = in_array('promociones', $localIntents, true);
            $memory['pending_all_branches'] = $askAllBranches;
            $memory['branch_explicit_for_choices'] = $explicitBranchInMsg;
            if (!$explicitBranchInMsg) {
                $memory['branch_id'] = null;
                $memory['branch_confirmed'] = false;
                unset($memory['product_id']);
            }
            return [
                'memory' => $memory,
                'indicator' => 'waiting',
                'text' => $this->conversation->buildProductChoiceText($matches),
                'interactive' => $this->conversation->buildProductChoiceInteractive($matches, $qtyChoice),
                'skip_ai_rewrite' => true,
                'products' => $memory['product_choices'],
                'intents' => ['producto'],
            ];
        }

        /** @var Product $product */
        $product = $matches->first();
        $previousProductId = (int) ($memory['product_id'] ?? 0);
        if ($previousProductId !== $product->id && empty($args['cantidad'])) {
            unset($memory['quantity']);
        }
        $memory['product_id'] = $product->id;
        $memory['product_choices'] = [];
        $memory['pending'] = null;
        unset($memory['branch_explicit_for_choices'], $memory['pending_all_branches']);

        // Re-check branch stickiness now that we know which product was matched
        if ($branch && $this->directory->match($cleanMessage, $branches)->isEmpty() && !$this->branchHintInMessage($normalizedRaw, $branch)) {
            $sameProduct = $previousProductId !== 0 && $previousProductId === (int) $product->id;
            $explicitRef = (bool) preg_match('/\b(ahi|alli|esa|ese|misma|mismo|sucursal)\b/', $normalizedRaw) || $this->catalog->isReference($normalizedRaw);
            $startsGreeting = (bool) preg_match('/^(?:hola|ola|buenas|buenos dias|buenas tardes|buenas noches)\b/', $normalizedRaw);
            if ($startsGreeting || (!$sameProduct && !$explicitRef)) {
                $branch = null;
            }
        }

        $priceAsked = (bool) array_intersect($localIntents, ['precio', 'promociones'])
            || (!empty($memory['pending_price']) && $this->catalog->isReference($normalizedRaw))
            || (in_array('precio', $memory['intents'] ?? [], true)
                && (bool) preg_match('/^(?:si|ese|esa|eso|correcto|exacto)\b/', $normalizedRaw)
                && (int) $product->id === $previousProductId);

        if (isset($memory['budget']) && $branch && $priceAsked) {
            $p = $this->catalog->priceValue($product, $branch);
            if ($p === null || $p > $memory['budget']) {
                return [
                    'memory' => $memory,
                    'indicator' => 'automatic',
                    'text' => 'Por ahora no encontré una opción autorizada con precio confirmado dentro de ese presupuesto.',
                    'intents' => ['precio'],
                ];
            }
        }

        $quantity = max(1, (int) ($memory['quantity'] ?? 1));
        $intentsOut = $priceAsked ? ['disponibilidad', 'precio'] : ['disponibilidad'];

        if (!$branch) {
            $branchesWithStock = $branches
                ->filter(fn (Agencia $b) => $this->catalog->availability($product, $b, $quantity) === true)
                ->values();
            $askedPromoOnProduct = in_array('promociones', $localIntents, true)
                || (bool) preg_match('/\b(promoci(?:on|ones)|promos?|ofertas?|descuentos?|rebajas?)\b/', $normalizedRaw);

            if ($branchesWithStock->isEmpty() && $this->conversation->isConfirmedOutOfStockEverywhere($product, $quantity, $branches)) {
                $memory['pending'] = null;
                $memory['branch_id'] = null;
                $memory['branch_confirmed'] = false;
                $memory['price_without_branch'] = true;
                unset($memory['pending_availability'], $memory['pending_price'], $memory['pending_promo']);

                return [
                    'memory' => $memory,
                    'indicator' => 'automatic',
                    'text' => $this->conversation->formatOutOfStockProductText($product, $quantity, $priceAsked, $askedPromoOnProduct),
                    'interactive' => null,
                    'skip_ai_rewrite' => true,
                    'products' => [$product->id],
                    'product_image' => $this->catalog->imageUrl($product),
                    'product_image_name' => $this->catalog->imageFilename($product),
                    'intents' => $askedPromoOnProduct ? array_values(array_unique([...$intentsOut, 'promociones'])) : $intentsOut,
                ];
            }

            if ($askAllBranches) {
                $sortedStock = WhatsAppBranchDirectory::sortBranches($branchesWithStock);
                $only = $sortedStock->count() === 1 ? $sortedStock->first() : null;
                $memory['branch_id'] = $only?->id;
                $memory['branch_confirmed'] = $only !== null;
                $memory['price_without_branch'] = true;
                unset($memory['pending_availability'], $memory['pending_price']);
                return [
                    'memory' => $memory,
                    'indicator' => 'automatic',
                    'text' => $this->conversation->formatAllBranchesProductText($product, $sortedStock, $priceAsked),
                    'skip_ai_rewrite' => true,
                    'availability_directory' => true,
                    'products' => [$product->id],
                    'product_image' => $this->catalog->imageUrl($product),
                    'product_image_name' => $this->catalog->imageFilename($product),
                    'intents' => $intentsOut,
                ];
            }

            $memory['pending'] = 'product_branch';
            $memory['pending_availability'] = true;
            $memory['pending_price'] = $priceAsked || $askedPromoOnProduct;
            $memory['pending_promo'] = $askedPromoOnProduct;
            $memory['branch_id'] = null;
            $memory['branch_confirmed'] = false;

            $introText = "¡Con gusto! Encontré *$product->nombre*. ¿En qué sucursal deseas consultar su disponibilidad" . ($priceAsked ? ', precio' : '') . ' y dirección?';
            if ($askedPromoOnProduct && ($pricingInfo = $this->catalog->pricingDetails($product))) {
                if (!empty($pricingInfo['tiene_descuento'])) {
                    $pctStr = rtrim(rtrim(number_format($pricingInfo['porcentaje'], 2, ',', '.'), '0'), ',');
                    $promoTag = !empty($pricingInfo['promocion']) ? " (*{$pricingInfo['promocion']}*)" : '';
                    $introText = "¡Sí! 😊 *{$product->nombre}* cuenta con *{$pctStr}% de descuento*{$promoTag}: de Bs {$pricingInfo['precio_normal_bs']} queda en *Bs {$pricingInfo['precio_final_bs']}*.\n\n¿En qué sucursal deseas consultar su disponibilidad y dirección?";
                } else {
                    $introText = "Encontré *{$product->nombre}* (precio en sucursal *Bs {$pricingInfo['precio_final_bs']}*, sin descuento promocional adicional en este momento).\n\n¿En qué sucursal deseas consultar su disponibilidad y dirección?";
                }
            }

            return [
                'memory' => $memory,
                'indicator' => 'waiting',
                'text' => $introText,
                'interactive' => $this->conversation->buildProductBranchInteractive($product, $branchesWithStock, $priceAsked || $askedPromoOnProduct),
                'skip_ai_rewrite' => $askedPromoOnProduct,
                'products' => [$product->id],
                'product_image' => $this->catalog->imageUrl($product),
                'product_image_name' => $this->catalog->imageFilename($product),
                'intents' => $askedPromoOnProduct ? array_values(array_unique([...$intentsOut, 'promociones'])) : $intentsOut,
            ];
        }

        $memory['branch_id'] = $branch->id;
        $memory['branch_confirmed'] = true;
        unset($memory['pending_availability'], $memory['pending_price']);

        $confirmed = $this->catalog->availability($product, $branch, $quantity);
        $branchLabel = WhatsAppBranchDirectory::proseName($branch);
        $dir = trim((string) $branch->direccion);
        $lines = [];
        if ($confirmed === true) {
            $qtyNote = $quantity > 1 ? " ({$quantity} unidades)" : '';
            $lines[] = "¡Con gusto! 😊 Sí contamos con disponibilidad de *{$product->nombre}*{$qtyNote} en *{$branchLabel}*.";
            if ($dir !== '') {
                $lines[] = "📍 Dirección: {$dir}.";
            }
        } elseif ($confirmed === false) {
            $qtyNote = $quantity > 1 ? " para {$quantity} unidades" : '';
            $lines[] = "Por el momento *{$product->nombre}* no tiene disponibilidad{$qtyNote} en *{$branchLabel}*.";
            $others = $branches->reject(fn (Agencia $b) => $b->id === $branch->id)
                ->filter(fn (Agencia $b) => $this->catalog->availability($product, $b, $quantity) === true)
                ->map(fn (Agencia $b) => WhatsAppBranchDirectory::proseName($b));
            if ($others->isNotEmpty()) {
                $lines[] = 'Lo tenemos disponible en: *' . $others->implode('*, *') . '*.';
            }
        } else {
            $lines[] = "*{$product->nombre}* en *{$branchLabel}*" . ($dir !== '' ? " (📍 {$dir})" : '') . '.';
            $lines[] = 'Por ahora no puedo confirmar la disponibilidad en tiempo real.';
        }
        if ($priceAsked) {
            $price = $this->catalog->price($product, $branch);
            $lines[] = $price ? "Su precio en sucursal es de *Bs {$price}*." : 'Nuestro equipo puede confirmarte el precio actualizado.';
        }

        return [
            'memory' => $memory,
            'indicator' => 'automatic',
            'text' => implode("\n", $lines),
            'products' => [$product->id],
            'product_image' => $this->catalog->imageUrl($product),
            'product_image_name' => $this->catalog->imageFilename($product),
            'intents' => $intentsOut,
        ];
    }

    private function resolveProductBranch(
        string $cleanMessage,
        string $normalizedRaw,
        array $args,
        \Illuminate\Support\Collection $branches,
        array $memory,
    ): ?Agencia {
        $msgMatches = $this->directory->match($cleanMessage, $branches);
        if ($msgMatches->count() === 1) {
            return $msgMatches->first();
        }
        if (!empty($args['sucursal']) && is_string($args['sucursal'])) {
            $argMatches = $this->directory->match($args['sucursal'], $branches);
            if ($argMatches->count() === 1) {
                $candidate = $argMatches->first();
                $fromProductMemory = !empty($memory['product_id'])
                    && !empty($memory['branch_confirmed'])
                    && (int) ($memory['branch_id'] ?? 0) === (int) $candidate->id;
                if ($fromProductMemory || $this->branchHintInMessage($normalizedRaw, $candidate)) {
                    return $candidate;
                }
            }
        }
        if (!empty($memory['branch_id'])) {
            $rejectsBranch = (bool) preg_match('/\b(otra|otro|esa\s+no|ese\s+no|ahi\s+no|alli\s+no|en\s+esa\s+no)\b/', $normalizedRaw);
            $startsGreeting = (bool) preg_match('/^(?:hola|ola|buenas|buen dia|buenos dias|buenas tardes|buenas noches)\b/', $normalizedRaw);
            $explicitBranchRef = !$rejectsBranch && (bool) preg_match('/\b(ahi|alli|esa|ese|misma|mismo|sucursal)\b/', $normalizedRaw);
            $productFollowUp = !$rejectsBranch && !empty($memory['product_id'])
                && ((bool) preg_match('/\b(precio|cuanto|cuesta|vale|sale|confirm\w*)\b/', $normalizedRaw) || $this->catalog->isReference($normalizedRaw));
            if (!$startsGreeting && ($explicitBranchRef || $productFollowUp)) {
                return $branches->firstWhere('id', (int) $memory['branch_id']);
            }
        }

        return null;
    }

    private function resolveProductMatches(
        string $cleanMessage,
        string $normalizedRaw,
        array $args,
        ?Agencia $branch,
        array $memory,
    ): ?\Illuminate\Support\Collection {
        $choices = $memory['product_choices'] ?? [];
        if ($choices && ($memory['pending'] ?? null) === 'presentation') {
            $pick = $args['seleccion_numero'] ?? (ctype_digit($normalizedRaw) ? (int) $normalizedRaw : null);
            if (is_numeric($pick) && isset($choices[(int) $pick - 1])) {
                $chosen = $this->catalog->find((int) $choices[(int) $pick - 1]);
                if ($chosen) {
                    return collect([$chosen]);
                }
            }
        }

        if (!empty($args['alternativa']) && !empty($memory['product_id'])) {
            $ref = $this->catalog->find((int) $memory['product_id']);
            if ($ref) {
                $alt = $this->catalog->alternatives($ref, $branch, $args['alternativa'] === 'mas_pequeno');
                if ($alt->isNotEmpty()) {
                    return $alt;
                }
            }
        }

        $searchArg = trim((string) ($args['busqueda'] ?? ''));
        $msgWithoutBranch = $branch ? $this->directory->withoutBranch($cleanMessage, $branch) : $cleanMessage;

        // When the customer's actual message has no new product words (e.g. "Precio", "Sí, ese", "En esa sucursal"),
        // always preserve the exact product already selected in memory before running any text search!
        if (!empty($memory['product_id']) && empty($args['alternativa']) && $this->catalog->isReference($msgWithoutBranch)) {
            $remembered = $this->catalog->find((int) $memory['product_id']);
            if ($remembered && $this->catalog->matchesRequestedFormAndGroup($cleanMessage, $remembered)) {
                return collect([$remembered]);
            }
        }

        if ($searchArg !== '') {
            $found = $this->conversation->filterRejectedProducts(
                $this->catalog->filterByRequestedForm($this->catalog->search($searchArg), $cleanMessage),
                $normalizedRaw,
                $memory
            );
            if ($found->isNotEmpty()) {
                return $found;
            }
        }
        if ($msgWithoutBranch !== '') {
            $found = $this->conversation->filterRejectedProducts(
                $this->catalog->search($msgWithoutBranch),
                $normalizedRaw,
                $memory
            );
            if ($found->isNotEmpty()) {
                return $found;
            }
        }

        $isFollowUpConfirmation = $this->catalog->isReference($msgWithoutBranch)
            || (bool) preg_match('/\b(si|ese|esa|eso|mismo|misma|producto|precio|cuanto|cuesta|vale|sale|dime|confirm\w*)\b/', $normalizedRaw);
        if (!empty($memory['product_id']) && $isFollowUpConfirmation) {
            $remembered = $this->catalog->find((int) $memory['product_id']);
            if ($remembered && $this->catalog->matchesRequestedFormAndGroup($cleanMessage, $remembered)) {
                return collect([$remembered]);
            }
        }

        if ($this->catalog->hasRestrictedMatch($searchArg !== '' ? $searchArg : $cleanMessage)) {
            return null;
        }

        return $this->catalog->isReference($cleanMessage) && ($memory['pending'] ?? null) !== 'product'
            ? collect()
            : null;
    }

    private function runBranchTool(
        string $cleanMessage,
        string $normalizedRaw,
        array $args,
        \Illuminate\Support\Collection $branches,
        CarbonImmutable $now,
        array $memory,
    ): array {
        $branch = $this->resolveToolBranch($cleanMessage, $normalizedRaw, $args, $branches, $memory, false);
        [$parsedDate, $parsedTime, $timeQuestion, $ambiguousTime] = $this->directory->when($normalizedRaw) + [3 => null];

        $explicitAddressOnly = (bool) preg_match('/\b(ubicacion(?:es)?|direccion(?:es)?|donde\s+(?:estan|quedan|se\s+ubican|queda|ubico))\b/', $normalizedRaw)
            && !preg_match('/\b(horari[oa]s?|hora|a\s+que\s+hora|hasta\s+que\s+hora|abiert[ao]s?|cerrad[ao]s?|atendiendo|atiend(?:e|en)|24\s*(?:horas?|hrs?|h))\b/', $normalizedRaw);
        $asksOpen = !$explicitAddressOnly && (!empty($args['solo_abiertas']) || !empty($args['hora']) || $parsedTime !== null
            || (bool) preg_match('/\b(abiert[ao]s?|atendiendo|atiend(?:e|en)\s+(?:ahora|ahorita|hoy|todavia))\b/', $normalizedRaw));
        $asks24h = !$explicitAddressOnly && (!empty($args['solo_24_horas']) || (bool) preg_match('/\b(24\s*(?:horas?|hrs?|h)|todo el dia)\b/', $normalizedRaw));
        $asksHours = !$explicitAddressOnly && ($asksOpen || $asks24h || !empty($args['fecha']) || !empty($args['incluir_horario']));
        $explicitAddressAsked = (bool) preg_match('/\b(ubicacion(?:es)?|direccion(?:es)?|donde|como\s+llego|mapas?|sucur[sz]ales)\b/', $normalizedRaw);
        $asksAddress = $explicitAddressOnly
            || (!empty($args['incluir_direccion']) && (!$asksOpen || $explicitAddressAsked || !empty($args['sucursal'])))
            || (!$asksOpen && !$asksHours && empty($args['sucursal']));

        if ($parsedDate !== null) {
            $memory['date'] = $parsedDate;
        } elseif (!empty($args['fecha']) && is_string($args['fecha']) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $args['fecha'], $fm)) {
            $y = (int) $fm[1];
            $m = (int) $fm[2];
            $d = (int) $fm[3];
            if ($y < $now->year && checkdate($now->year, $m, $d)) {
                $candidate = sprintf('%04d-%02d-%02d', $now->year, $m, $d);
                $y = ($candidate < $now->toDateString() && checkdate($now->year + 1, $m, $d)) ? $now->year + 1 : $now->year;
            }
            $memory['date'] = checkdate($m, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $m, $d) : ($memory['date'] ?? null);
        } else {
            $memory['date'] = $memory['date'] ?? null;
        }
        if (!empty($args['hora']) && is_string($args['hora']) && preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $args['hora'])) {
            $memory['time'] = $args['hora'];
        } elseif ($parsedTime !== null) {
            $memory['time'] = $parsedTime;
        } elseif (!$asksOpen) {
            $memory['time'] = null;
        }
        $memory['ambiguous_time'] = $ambiguousTime;

        if ($timeQuestion && $asksHours) {
            $memory['pending'] = 'time';
            return [
                'memory' => $memory,
                'indicator' => 'waiting',
                'text' => $timeQuestion,
                'intents' => array_filter([$asksOpen ? 'abierta' : null, $asksHours ? 'horario' : null]),
            ];
        }

        if (!in_array($memory['pending'] ?? null, ['product_branch', 'presentation', 'product'], true)) {
            $memory['pending'] = null;
        }
        $memory['branch_id'] = $branch?->id ?? ($memory['branch_id'] ?? null);
        $memory['branch_confirmed'] = $branch !== null;
        $date = !empty($memory['date']) ? CarbonImmutable::parse($memory['date'], WhatsAppBranchDirectory::ZONE) : $now;
        $time = $memory['time'] ?? ($date->isSameDay($now) ? $now->format('H:i') : null);

        if ($asks24h) {
            $targets = ($branch ? collect([$branch]) : $branches)->filter(function (Agencia $b) use ($date) {
                $windows = $this->directory->scheduled($b, $date);
                return $windows !== null ? in_array(['00:00', '24:00'], $windows, true) : (bool) preg_match('/\b24\s*(?:horas?|hrs?|h)\b/i', (string) $b->horario);
            });
            $text = $targets->isEmpty()
                ? 'Por ahora no tengo una sucursal registrada con atención de 24 horas para esa fecha.'
                : $targets->map(fn (Agencia $b) => '*' . WhatsAppBranchDirectory::proseName($b) . "*\n" . ($b->direccion ? "Dirección: $b->direccion" : ''))->implode("\n\n");
        } elseif (!$branch) {
            $hoursOnly = ($asksHours || $asksOpen) && !$asksAddress;
            $addressOnly = $asksAddress && !$asksHours && !$asksOpen;
            $openHeading = null;
            if ($asksOpen && $time !== null) {
                $isRightNow = empty($memory['time']) && (empty($memory['date']) || $date->isSameDay($now));
                $openCount = $branches->filter(fn (Agencia $b) => $this->directory->isWithinHours($this->directory->scheduled($b, $date) ?? [], $time))->count();
                $moment = $this->directory->formatMoment($date, $time);
                if ($isRightNow && $openCount === $branches->count()) {
                    $openHeading = "¡Gracias por tu consulta! 😊 En este momento (*$moment*, hora de Bolivia) todas nuestras sucursales están abiertas:";
                } elseif ($isRightNow && $openCount > 0) {
                    $openHeading = "¡Gracias por tu consulta! 😊 En este momento (*$moment*, hora de Bolivia) estas son nuestras sucursales en atención:";
                } elseif ($openCount > 0) {
                    $time12 = trim(preg_replace('/^\S+\s+/', '', $moment));
                    $whenLabel = !empty($memory['date']) ? "el *$moment*" : "a las *$time12*";
                    $openHeading = "¡Con gusto! 😊 Este es el estado de atención $whenLabel (hora de Bolivia):";
                }
            }
            if ($openHeading === null) {
                $openHeading = match (true) {
                    $hoursOnly => '¡Con gusto! 😊 Estos son los horarios de atención de nuestras sucursales de *Farmacias Santidad Divina*:',
                    $addressOnly => '¡Con gusto! 😊 Aquí tienes las direcciones de nuestras sucursales de *Farmacias Santidad Divina*:',
                    default => '¡Con gusto! 😊 Aquí tienes nuestras sucursales de *Farmacias Santidad Divina* con sus direcciones y horarios:',
                };
            }
            $msgs = $this->directory->directoryMessages($branches, $date, $asksOpen ? $time : null, $hoursOnly, $addressOnly, $openHeading);
            $text = implode("\n\n", $msgs);
        } else {
            $text = $this->conversation->formatSingleBranchReply(
                $branches,
                $branch,
                $date,
                $time,
                $asksHours,
                $asksAddress,
                $asksOpen,
                !empty($memory['date']),
                !empty($memory['time']),
            );
        }

        return [
            'memory' => $memory,
            'indicator' => 'automatic',
            'text' => $text,
            'intents' => array_values(array_filter([
                $asksOpen ? 'abierta' : null,
                $asksHours ? 'horario' : null,
                $asksAddress ? 'direccion' : null,
            ])) ?: ['horario'],
        ];
    }

    private function resolveToolBranch(
        string $cleanMessage,
        string $normalizedRaw,
        array $args,
        \Illuminate\Support\Collection $branches,
        array $memory,
        bool $allowRemembered,
    ): ?Agencia {
        $msgMatches = $this->directory->match($cleanMessage, $branches);
        if ($msgMatches->count() === 1) {
            return $msgMatches->first();
        }
        if (!empty($args['sucursal']) && is_string($args['sucursal'])) {
            $argMatches = $this->directory->match($args['sucursal'], $branches);
            if ($argMatches->count() === 1) {
                $candidate = $argMatches->first();
                $fromMemory = !empty($memory['branch_confirmed']) && (int) ($memory['branch_id'] ?? 0) === (int) $candidate->id;
                if ($fromMemory || $this->branchHintInMessage($normalizedRaw, $candidate)) {
                    return $candidate;
                }
            }
        }
        if ($allowRemembered && !empty($memory['branch_id']) && preg_match('/^y\b|\b(ahi|alli|esa|ese)\b/', $normalizedRaw)) {
            return $branches->firstWhere('id', (int) $memory['branch_id']);
        }
        if (!empty($memory['order_branch_id'])
            && !preg_match('/\b(sucur[sz]ales|direcciones|ubicaciones|todas|cuales|abiertas|otra|otro|esa\s+no|ese\s+no|ahi\s+no|alli\s+no)\b/', $normalizedRaw)) {
            return $branches->firstWhere('id', (int) $memory['order_branch_id']);
        }

        return null;
    }

    private function branchHintInMessage(string $normalizedMessage, Agencia $branch): bool
    {
        $branchTokens = preg_split('/[^a-z0-9]+/', $this->language->normalize($branch->nombre), -1, PREG_SPLIT_NO_EMPTY);
        $msgWords = preg_split('/[^a-z0-9]+/', $normalizedMessage, -1, PREG_SPLIT_NO_EMPTY);
        $ignore = ['santidad', 'divina', 'farmacia', 'casa', 'matriz', 'parque', 'mercado', 'union'];
        foreach ($branchTokens as $bt) {
            if (strlen($bt) < 4 || in_array($bt, $ignore, true)) {
                continue;
            }
            foreach ($msgWords as $mw) {
                if (strlen($mw) >= 4 && ($mw === $bt || levenshtein($mw, $bt) <= 2)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function buildStructuredResults(
        SupportCase $case,
        string $message,
        array $plan,
        array $toolCalls,
        array $topics,
    ): array {
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
        $ctx = $plan['ai_context'] ?? $plan['context'] ?? [];
        $intents = !empty($plan['ai_context']['intents'])
            ? array_values(array_unique($plan['ai_context']['intents']))
            : array_values(array_unique(array_merge($ctx['intents'] ?? [], $topics)));
        $results = [
            'empresa' => 'Farmacias Santidad Divina (Oruro, Bolivia)',
            'dia_semana_bolivia' => ucfirst(explode(' ', $this->directory->formatMoment($now))[0]),
            'hora_12h_bolivia' => trim(preg_replace('/^\S+\s+/', '', $this->directory->formatMoment($now))),
            'hora_actual_bolivia' => $now->format('H:i'),
            'fecha_actual_bolivia' => $now->format('d/m/Y'),
        ];

        $pending = $ctx['pending'] ?? null;
        if ($pending === 'time' && !empty($ctx['ambiguous_time'])) {
            $branch = !empty($ctx['branch_id']) ? $this->directory->active()->firstWhere('id', (int) $ctx['branch_id']) : null;
            $results['requiere_aclaracion'] = [
                'tipo' => 'am_pm',
                'hora_ambigua' => $ctx['ambiguous_time'],
                'sucursal' => $branch?->nombre,
                'instruccion' => "Preguntar amablemente si se refiere a las {$ctx['ambiguous_time']} a. m. (mañana/madrugada) o p. m. (tarde/noche).",
            ];
            return $results;
        }
        if ($pending === 'location') {
            $results['requiere_aclaracion'] = [
                'tipo' => 'ubicacion',
                'instruccion' => 'Invitar amablemente a compartir su ubicación en WhatsApp o indicar qué sucursal o zona desea consultar.',
            ];
            return $results;
        }

        // Promotions data
        if (isset($plan['ai_promotions']) || in_array('promociones', $intents, true)
            || collect($toolCalls)->contains(fn ($c) => ($c['name'] ?? '') === 'consultar_promociones')) {
            $branch = !empty($ctx['branch_id']) ? $this->directory->active()->firstWhere('id', (int) $ctx['branch_id']) : null;
            $promos = $plan['ai_promotions'] ?? $this->promotions->active($branch, $message);
            $results['promociones'] = [
                'sucursal_filtrada' => $branch?->nombre,
                'total_vigentes' => count($promos),
                'lista' => $promos,
                'nota' => count($promos) === 0
                    ? 'Por ahora no hay promociones generales registradas en este canal. Ofrece revisar el precio actual o descuento puntual si el cliente indica qué producto y sucursal le interesa.'
                    : 'Comparte las promociones vigentes con naturalidad y ofrece consultar productos o sucursales específicas.',
            ];
        }

        // Services data (delivery / pagos / facturacion)
        $serviceTopics = array_intersect(['delivery', 'pagos'], $intents);
        $serviceCalls = collect($toolCalls)->filter(fn ($c) => ($c['name'] ?? '') === 'consultar_servicios');
        if ($serviceTopics || $serviceCalls->isNotEmpty()) {
            $results['servicios'] = [];
            $normMsg = $this->language->normalize($message);
            $wantsInvoice = (bool) preg_match('/\b(factura[sn]?|nit)\b/', $normMsg)
                || $serviceCalls->contains(fn ($c) => ($c['arguments']['tipo'] ?? '') === 'facturacion');
            if ($wantsInvoice) {
                $results['servicios']['facturacion'] = 'Emitimos factura en todas nuestras sucursales presentando NIT o CI y razón social al momento de la compra.';
            }
            foreach (['delivery', 'pagos'] as $srv) {
                if (!$serviceTopics || in_array($srv, $serviceTopics, true) || $serviceCalls->contains(fn ($c) => in_array($c['arguments']['tipo'] ?? 'todos', [$srv, 'todos'], true))) {
                    $configured = trim((string) config("services.whatsapp_webhook.public_$srv"));
                    $results['servicios'][$srv] = $configured !== ''
                        ? $configured
                        : ($srv === 'delivery'
                            ? 'La disponibilidad y tarifa de envío a domicilio dependen de la zona en Oruro; nuestro equipo puede confirmarlo y coordinarlo.'
                            : 'En nuestras sucursales se acepta pago en efectivo y mediante código QR; otros medios de pago específicos los confirma nuestro equipo.');
                }
            }
        }

        // Products data
        if (!empty($plan['products']) || in_array($pending, ['product', 'product_branch', 'presentation'], true)
            || array_intersect(['producto', 'disponibilidad', 'precio'], $intents)
            || collect($toolCalls)->contains(fn ($c) => ($c['name'] ?? '') === 'consultar_productos')) {
            $priceAsked = (bool) array_intersect($this->language->detect($message), ['precio', 'promociones'])
                || !empty($ctx['pending_price'])
                || in_array('precio', $plan['ai_context']['intents'] ?? [], true);
            $results['consulta_productos'] = $this->structuredProductFacts($ctx, $plan, $message, $priceAsked);
        }

        // Branches / schedules / open-closed data
        $branchTopics = array_intersect(['horario', 'abierta', 'direccion', 'sucursales', 'cercana'], $intents);
        if ($branchTopics || collect($toolCalls)->contains(fn ($c) => ($c['name'] ?? '') === 'consultar_sucursales')) {
            $results['consulta_sucursales'] = $this->structuredBranchFacts($ctx, $branchTopics ?: ['horario', 'direccion'], $now, $message, $plan);
        }

        // Reference reply note if nothing operational matched (e.g. greeting/courtesy/clarification)
        if (count($results) === 3) {
            $results['respuesta_base'] = $plan['reply'][0] ?? '';
        }

        return $results;
    }

    private function structuredProductFacts(array $ctx, array $plan, string $message, bool $priceAsked = false): array
    {
        $pending = $ctx['pending'] ?? null;
        if ($pending === 'product') {
            return [
                'requiere_aclaracion' => 'producto',
                'instruccion' => 'Pregunta amablemente en 1 oración directa qué producto está buscando (sin preguntar por presentación ni sucursal).',
            ];
        }
        if ($pending === 'presentation' && !empty($ctx['product_choices'])) {
            $options = [];
            foreach (array_values($ctx['product_choices']) as $i => $id) {
                $item = $this->catalog->find((int) $id);
                if ($item) {
                    $options[] = ['numero' => $i + 1, 'nombre' => $item->nombre];
                }
            }
            return [
                'requiere_aclaracion' => 'producto',
                'opciones_producto' => $options,
                'instruccion' => 'Invita brevemente a elegir uno de los productos en los botones de abajo.',
            ];
        }

        $productId = $ctx['product_id'] ?? ($plan['products'][0] ?? null);
        $product = $productId ? $this->catalog->find((int) $productId) : null;
        if (!$product) {
            return [
                'encontrado' => false,
                'mensaje_referencia' => $plan['reply'][0] ?? 'No se encontró una presentación autorizada que cumpla esa condición.',
            ];
        }

        $quantity = max(1, (int) ($ctx['quantity'] ?? 1));
        $isOtc = $product->whatsapp_classification === 'otc';
        $otcFlag = $isOtc ? [
            'medicamento_venta_libre' => true,
            'restriccion' => 'Informar solo precio, disponibilidad y sucursal. No describir usos, síntomas, dosis ni recomendar.',
        ] : [];
        $branch = !empty($ctx['branch_id']) ? $this->directory->active()->firstWhere('id', (int) $ctx['branch_id']) : null;
        $activeBranches = $this->directory->active();
        $branchesWithStockModels = $activeBranches
            ->filter(fn (Agencia $b) => $this->catalog->availability($product, $b, $quantity) === true)
            ->values();
        $availableBranches = $branchesWithStockModels
            ->map(fn (Agencia $b) => WhatsAppBranchDirectory::proseName($b))
            ->values()
            ->all();

        if (!$branch) {
            if ($branchesWithStockModels->isEmpty() && $this->conversation->isConfirmedOutOfStockEverywhere($product, $quantity, $activeBranches)) {
                $pricingDetails = $priceAsked ? $this->catalog->pricingDetails($product) : null;
                $firstBranch = $activeBranches->first();
                $priceValue = $pricingDetails['precio_final_num'] ?? (($priceAsked && $firstBranch) ? $this->catalog->priceValue($product, $firstBranch) : null);
                $priceFormatted = $pricingDetails['precio_final_bs'] ?? (($priceAsked && $firstBranch) ? $this->catalog->price($product, $firstBranch) : null);
                $hasDiscount = !empty($pricingDetails['tiene_descuento']);

                return $otcFlag + [
                    'encontrado' => true,
                    'producto' => $product->nombre,
                    'marca' => $product->marca,
                    'cantidad_consultada' => $quantity,
                    'agotado_en_todas_las_sucursales' => true,
                    'sucursales_con_stock' => [],
                    'detalle_sucursales_con_stock' => [],
                    'precio_solicitado' => $priceAsked,
                    'precio_bs' => $priceFormatted,
                    'precio_numerico' => $priceValue,
                    'tiene_descuento' => $hasDiscount,
                    'descuento_porcentaje' => $hasDiscount ? $pricingDetails['porcentaje'] : null,
                    'precio_normal_bs' => $hasDiscount ? $pricingDetails['precio_normal_bs'] : null,
                    'precio_normal_numerico' => $hasDiscount ? $pricingDetails['precio_normal_num'] : null,
                    'requiere_aclaracion' => null,
                    'menu_interactivo_adjunto' => false,
                    'instruccion' => 'Informa cordialmente que por el momento *' . $product->nombre . '* se encuentra sin stock disponible en nuestras sucursales y pregunta si desea consultar otra presentación o algún otro producto. PROHIBIDO decir que sí contamos con el producto o invitar a elegir sucursal.',
                ];
            }

            $hasInteractive = $pending === 'product_branch' && !empty($plan['reply'][2]);
            if ($hasInteractive) {
                return $otcFlag + [
                    'encontrado' => true,
                    'producto' => $product->nombre,
                    'marca' => $product->marca,
                    'cantidad_consultada' => $quantity,
                    'precio_solicitado' => $priceAsked,
                    'requiere_aclaracion' => 'sucursal',
                    'menu_interactivo_adjunto' => true,
                    'instruccion' => 'Confirma brevemente en 1 o 2 oraciones que contamos con *' . $product->nombre . '* e invita a elegir una sucursal del menú interactivo de abajo para ver disponibilidad' . ($priceAsked ? ', precio' : '') . ' y dirección. PROHIBIDO nombrar sucursales individuales o decir cuántas son.',
                ];
            }

            $branchDetails = $branchesWithStockModels
                ->map(fn (Agencia $b) => [
                    'nombre' => WhatsAppBranchDirectory::proseName($b),
                    'direccion' => trim((string) $b->direccion) ?: null,
                ])->values()->all();

            return $otcFlag + [
                'encontrado' => true,
                'producto' => $product->nombre,
                'marca' => $product->marca,
                'cantidad_consultada' => $quantity,
                'precio_solicitado' => $priceAsked,
                'sucursales_con_stock' => $availableBranches,
                'detalle_sucursales_con_stock' => $branchDetails,
                'requiere_aclaracion' => $pending === 'product_branch' ? 'sucursal' : null,
                'menu_interactivo_adjunto' => false,
                'instruccion' => 'Responde citando el nombre completo del producto y enumera TODAS las sucursales de `sucursales_con_stock` donde figura disponibilidad (no menciones solo una si hay varias).',
            ];
        }

        $branchLabel = WhatsAppBranchDirectory::proseName($branch);
        $stockOk = $this->catalog->availability($product, $branch, $quantity);
        $otherBranches = $stockOk === false
            ? $this->directory->active()
                ->reject(fn (Agencia $b) => $b->id === $branch->id)
                ->filter(fn (Agencia $b) => $this->catalog->availability($product, $b, $quantity) === true)
                ->map(fn (Agencia $b) => WhatsAppBranchDirectory::proseName($b))
                ->values()
                ->all()
            : [];
        $pricingDetails = $priceAsked ? $this->catalog->pricingDetails($product, $branch) : null;
        $priceValue = $pricingDetails['precio_final_num'] ?? ($priceAsked ? $this->catalog->priceValue($product, $branch) : null);
        $priceFormatted = $pricingDetails['precio_final_bs'] ?? ($priceAsked ? $this->catalog->price($product, $branch) : null);
        $promoLabel = $pricingDetails['promocion'] ?? (($priceAsked && $priceValue !== null) ? $this->catalog->promotion($product, $branch) : null);
        $hasDiscount = !empty($pricingDetails['tiene_descuento']);

        return $otcFlag + [
            'encontrado' => true,
            'producto' => $product->nombre,
            'marca' => $product->marca,
            'sucursal' => $branchLabel,
            'direccion_sucursal' => trim((string) $branch->direccion) ?: null,
            'cantidad_consultada' => $quantity,
            'disponible_en_sucursal' => $stockOk,
            'otras_sucursales_con_stock' => $otherBranches,
            'precio_solicitado' => $priceAsked,
            'canal_precios_habilitado' => config('services.whatsapp_webhook.catalog_price_channel') === 'physical',
            'precio_bs' => $priceFormatted,
            'precio_numerico' => $priceValue,
            'tiene_descuento' => $hasDiscount,
            'descuento_porcentaje' => $hasDiscount ? $pricingDetails['porcentaje'] : null,
            'precio_normal_bs' => $hasDiscount ? $pricingDetails['precio_normal_bs'] : null,
            'precio_normal_numerico' => $hasDiscount ? $pricingDetails['precio_normal_num'] : null,
            'promocion_aplicable' => $promoLabel,
        ];
    }

    private function structuredBranchFacts(array $ctx, array $branchTopics, CarbonImmutable $now, string $message, array $plan = []): array
    {
        $branches = $this->directory->active();
        $date = !empty($ctx['date']) ? CarbonImmutable::parse($ctx['date'], WhatsAppBranchDirectory::ZONE) : $now;
        $checkTime = $ctx['time'] ?? ($date->isSameDay($now) ? $now->format('H:i') : null);
        $explicitlySelected = !empty(($plan['context']['branch_id'] ?? null));
        $selected = $explicitlySelected ? $branches->firstWhere('id', (int) $plan['context']['branch_id']) : null;
        $normalized = $this->language->normalize($message);
        $asks24h = (bool) preg_match('/\b(24\s*(?:horas?|hrs?|h)|todo el dia|dia y noche)\b/', $normalized);
        $asksOpenOnly = !$selected && (in_array('abierta', $branchTopics, true) || !empty($ctx['time'])) && !in_array('sucursales', $branchTopics, true);
        $includeSchedule = (bool) array_intersect(['horario', 'abierta', 'sucursales'], $branchTopics) || $asks24h;
        $includeAddress = (bool) array_intersect(['direccion', 'sucursales', 'cercana'], $branchTopics) || !$includeSchedule;

        $targets = $selected ? collect([$selected]) : $branches;
        $items = [];
        foreach ($targets as $b) {
            $windows = $this->directory->scheduled($b, $date);
            $verified = $windows !== null;
            $isOpen = ($verified && $checkTime !== null) ? $this->directory->isWithinHours($windows, $checkTime) : null;
            $is24h = false;
            if ($verified) {
                $sorted = $windows;
                sort($sorted);
                $end = '00:00';
                $contiguous = true;
                foreach ($sorted as [$s, $f]) {
                    if ($s > $end) {
                        $contiguous = false;
                        break;
                    }
                    $end = max($end, $f);
                }
                $is24h = $contiguous && $end === '24:00';
            } else {
                $is24h = (bool) preg_match('/\b24\s*(?:horas?|hrs?|h)\b/i', (string) $b->horario);
            }

            if ($asks24h && !$is24h) {
                continue;
            }
            if ($asksOpenOnly && $verified && $isOpen === false) {
                continue;
            }

            $habitual = implode(' · ', array_unique(array_filter([
                trim((string) $b->atencion),
                trim((string) $b->horario),
            ])));

            $map = trim((string) $b->gps);
            if (!filter_var($map, FILTER_VALIDATE_URL) || parse_url($map, PHP_URL_SCHEME) !== 'https') {
                $map = is_numeric($b->latitud) && is_numeric($b->longitud)
                    && abs((float) $b->latitud) <= 90 && abs((float) $b->longitud) <= 180
                    ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode("$b->latitud,$b->longitud")
                    : null;
            }

            $alternatives = [];
            if ($includeSchedule && $selected && $isOpen === false && $checkTime !== null) {
                $alternatives = $branches->reject(fn (Agencia $other) => $other->id === $b->id)
                    ->filter(fn (Agencia $other) => $this->directory->isWithinHours($this->directory->scheduled($other, $date) ?? [], $checkTime))
                    ->pluck('nombre')
                    ->values()
                    ->all();
            }

            $row = ['nombre' => WhatsAppBranchDirectory::proseName($b)];
            if ($includeAddress || ($selected && $isOpen === true)) {
                $row['direccion'] = trim((string) $b->direccion) ?: null;
            }
            if ($includeAddress && (in_array('direccion', $branchTopics, true) || in_array('cercana', $branchTopics, true))) {
                $row['mapa_url'] = $map;
            }
            if ($includeSchedule) {
                $row['horario_verificado'] = $verified;
                $row['ventanas_fecha'] = $verified ? array_map(fn ($w) => "{$w[0]} a {$w[1]}", $windows) : null;
                if (!$verified && $habitual !== '') {
                    $row['horario_habitual_texto'] = $habitual;
                }
                $row['abierta_en_consulta'] = $isOpen;
                $row['es_24_horas'] = $is24h;
                $row['alternativas_abiertas'] = $alternatives ?: null;
            }
            $items[] = $row;
        }

        if ($asksOpenOnly && collect($items)->contains(fn ($r) => ($r['abierta_en_consulta'] ?? null) === true)) {
            $items = array_values(array_filter($items, fn ($r) => ($r['abierta_en_consulta'] ?? null) === true));
        }

        $isRightNow = empty($ctx['time']) && (empty($ctx['date']) || $date->isSameDay($now));
        if (count($items) === 1 && ($items[0]['abierta_en_consulta'] ?? null) === true && empty($items[0]['direccion'])) {
            $singleBranchModel = $branches->first(fn (Agencia $m) => WhatsAppBranchDirectory::proseName($m) === $items[0]['nombre']);
            if ($singleBranchModel && trim((string) $singleBranchModel->direccion) !== '') {
                $items[0]['direccion'] = trim((string) $singleBranchModel->direccion);
            }
        }

        $momentText = $this->directory->formatMoment($date, $checkTime);
        $hour12Query = trim(preg_replace('/^\S+\s+/', '', $momentText));
        $now12h = trim(preg_replace('/^\S+\s+/', '', $this->directory->formatMoment($now)));
        $openCount = collect($items)->filter(fn ($r) => ($r['abierta_en_consulta'] ?? null) === true)->count();
        $all24h = count($items) > 0 && collect($items)->every(fn ($r) => !empty($r['es_24_horas']));
        $groupedSchedules = [];
        if ($includeSchedule && count($items) > 1) {
            foreach ($items as $r) {
                $label = !empty($r['es_24_horas'])
                    ? '24 horas (00:00 a 24:00)'
                    : (!empty($r['ventanas_fecha']) ? implode(', ', $r['ventanas_fecha']) : ($r['horario_habitual_texto'] ?? 'Por confirmar'));
                $groupedSchedules[$label][] = $r['nombre'];
            }
        }

        $instruccion = null;
        if (!$isRightNow) {
            $whenPhrase = !empty($ctx['date']) && !$date->isSameDay($now)
                ? ('el ' . $date->format('d/m/Y') . (!empty($ctx['time']) ? " a las *{$hour12Query}*" : ''))
                : "a las *{$hour12Query}*";
            if ($openCount === 1 && count($items) === 1) {
                $onlyName = $items[0]['nombre'];
                $onlyDir = !empty($items[0]['direccion']) ? " (ubicada en {$items[0]['direccion']})" : '';
                $instruccion = "PROHIBIDO decir 'en este momento' o 'ahorita' (la hora actual es {$now12h}, pero el cliente pregunta por horario futuro/específico: {$whenPhrase}) y PROHIBIDO hablar en plural ('nuestras sucursales'). Responde con calidez en singular indicando que {$whenPhrase} sí atiende nuestra sucursal de 24 horas *{$onlyName}*{$onlyDir}, y cierra preguntando si desea consultar algún producto en particular (NO preguntes qué sucursal le queda más cómoda porque solo esa está abierta a esa hora).";
            } else {
                $instruccion = "PROHIBIDO decir 'en este momento' o 'ahorita' (la hora actual es {$now12h}, pero el cliente pregunta por {$whenPhrase}). Responde con calidez indicando la atención exactamente para {$whenPhrase}.";
            }
        }

        return [
            'fecha_evaluada' => $date->format('d/m/Y'),
            'es_momento_actual' => $isRightNow,
            ...($isRightNow || !empty($ctx['date']) ? ['dia_semana_consulta' => ucfirst(explode(' ', $momentText)[0])] : []),
            'hora_12h_consulta' => $hour12Query,
            'es_hoy' => $date->isSameDay($now),
            'hora_evaluada' => $checkTime,
            'filtro_24_horas' => $asks24h,
            'solo_abiertas_consultadas' => $asksOpenOnly && $isRightNow,
            'consulta_horario_especifico' => !$isRightNow,
            'sucursal_especifica' => $explicitlySelected,
            'total_sucursales_activas' => $branches->count(),
            'total_abiertas_en_consulta' => $openCount,
            'todas_abiertas' => $openCount > 0 && $openCount === $branches->count(),
            'todas_son_24_horas' => $all24h,
            'resumen_por_horario' => $groupedSchedules ?: null,
            ...($instruccion !== null ? ['instruccion_redaccion' => $instruccion] : []),
            'total_sucursales_devueltas' => count($items),
            'sucursales' => $items,
        ];
    }

    private function buildGrounding(array $toolResults, string $sanitizedQuery): array
    {
        $grounding = $this->emptyGrounding($sanitizedQuery);
        $json = json_encode($toolResults, JSON_UNESCAPED_UNICODE) ?: '';

        // Collect URLs
        if (preg_match_all('#https?://[^\s"\\\]+#u', $json, $urls)) {
            $grounding['urls'] = array_values(array_unique($urls[0]));
        }

        // Promotions percentages
        if (isset($toolResults['promociones'])) {
            $grounding['queried_promotions'] = true;
        }
        foreach ($toolResults['promociones']['lista'] ?? [] as $promo) {
            if (isset($promo['porcentaje'])) {
                $grounding['percentages'][] = round((float) $promo['porcentaje'], 2);
            }
        }

        // Product prices, stock & promo percentages
        if (isset($toolResults['consulta_productos'])) {
            $prod = $toolResults['consulta_productos'];
            if (!empty($prod['encontrado']) && !empty($prod['producto'])) {
                $pTokens = [];
                foreach (preg_split('/[^a-z0-9]+/', $this->language->normalize((string) $prod['producto'])) as $pt) {
                    if (strlen($pt) >= 4 && !in_array($pt, ['para', 'trat', 'comp', 'caps'], true)) {
                        $pTokens[] = $pt;
                    }
                }
                if ($pTokens) {
                    $grounding['product_tokens'] = array_values(array_unique(array_slice($pTokens, 0, 4)));
                    $grounding['requires_product_mention'] = true;
                }
            }
            if (array_key_exists('disponible_en_sucursal', $prod) || array_key_exists('sucursales_con_stock', $prod)) {
                $grounding['checked_stock'] = true;
                $grounding['any_stock'] = ($prod['disponible_en_sucursal'] ?? false) === true
                    || !empty($prod['sucursales_con_stock'])
                    || !empty($prod['otras_sucursales_con_stock']);
                if (empty($prod['sucursal']) && empty($prod['requiere_aclaracion']) && count($prod['sucursales_con_stock'] ?? []) >= 2) {
                    $stockTokens = [];
                    foreach ($prod['sucursales_con_stock'] as $bName) {
                        foreach (preg_split('/[^a-z0-9]+/', $this->language->normalize((string) $bName)) as $bt) {
                            if (strlen($bt) >= 4 && !in_array($bt, ['santidad', 'divina', 'farmacia', 'parque', 'mercado'], true)) {
                                $stockTokens[] = $bt;
                                break;
                            }
                        }
                    }
                    $grounding['stock_branch_tokens'] = array_values(array_unique($stockTokens));
                }
            }
            if (isset($prod['precio_numerico']) && is_numeric($prod['precio_numerico'])) {
                $grounding['price_allowed'] = true;
                $grounding['prices'][] = round((float) $prod['precio_numerico'], 2);
                if (isset($prod['precio_normal_numerico']) && is_numeric($prod['precio_normal_numerico'])) {
                    $grounding['prices'][] = round((float) $prod['precio_normal_numerico'], 2);
                }
                if (!empty($prod['precio_solicitado'])) {
                    $grounding['requires_price_bs'] = true;
                }
            }
            if (isset($prod['descuento_porcentaje']) && is_numeric($prod['descuento_porcentaje']) && (float) $prod['descuento_porcentaje'] > 0) {
                $grounding['percentages'][] = round((float) $prod['descuento_porcentaje'], 2);
            }
            if (!empty($prod['promocion_aplicable']) && preg_match_all('/(\d+(?:[.,]\d{1,2})?)\s*%/', (string) $prod['promocion_aplicable'], $pm)) {
                foreach ($pm[1] as $p) {
                    $grounding['percentages'][] = round((float) str_replace(',', '.', $p), 2);
                }
            }
        }

        // Branch hours & open/closed truthfulness
        if (isset($toolResults['consulta_sucursales'])) {
            $br = $toolResults['consulta_sucursales'];
            $grounding['checked_open'] = true;
            $grounding['queried_specific_moment'] = ($br['es_momento_actual'] ?? true) === false;
            $grounding['hours'] = array_merge($grounding['hours'], [0, 12, 24]);
            if (!empty($br['hora_evaluada'])) {
                $this->addTimeTokens((string) $br['hora_evaluada'], $grounding['hours'], $grounding['exact_times']);
            }
            if (!empty($toolResults['hora_actual_bolivia'])) {
                $this->addTimeTokens((string) $toolResults['hora_actual_bolivia'], $grounding['hours'], $grounding['exact_times']);
            }
            $branchTokens = [];
            foreach ($br['sucursales'] ?? [] as $item) {
                foreach (preg_split('/[^a-z0-9]+/', $this->language->normalize((string) ($item['nombre'] ?? ''))) as $tok) {
                    if (strlen($tok) >= 4 && !in_array($tok, ['santidad', 'divina', 'farmacia', 'parque', 'mercado'], true)) {
                        $branchTokens[] = $tok;
                    }
                }
                if (str_contains(strtolower((string) ($item['nombre'] ?? '')), 'casa matriz')) {
                    $branchTokens[] = 'casa matriz';
                    $branchTokens[] = 'central';
                }
                if (($item['abierta_en_consulta'] ?? null) === true) {
                    $grounding['any_open'] = true;
                }
                if (($item['horario_verificado'] ?? true) === false) {
                    $grounding['has_unverified_hours'] = true;
                }
                foreach ($item['ventanas_fecha'] ?? [] as $win) {
                    $this->extractScheduleTimes((string) $win, $grounding['hours'], $grounding['exact_times']);
                }
                if (!empty($item['horario_habitual_texto'])) {
                    $this->extractScheduleTimes((string) $item['horario_habitual_texto'], $grounding['hours'], $grounding['exact_times']);
                }
            }
            if (empty($br['sucursal_especifica'])) {
                $nowRef = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
                foreach ($this->directory->active() as $activeBranch) {
                    foreach ($this->directory->scheduled($activeBranch, $nowRef) ?? [] as [$winStart, $winEnd]) {
                        $this->addTimeTokens((string) $winStart, $grounding['hours'], $grounding['exact_times']);
                        $this->addTimeTokens((string) $winEnd, $grounding['hours'], $grounding['exact_times']);
                    }
                }
            }
            $grounding['branch_tokens'] = array_values(array_unique($branchTokens));
            $grounding['requires_branch_mention'] = !isset($toolResults['requiere_aclaracion']) && !empty($grounding['branch_tokens']);
            $grounding['all_branches_24h'] = (bool) ($br['todas_son_24_horas'] ?? false);
            $hasScheduleInfo = collect($br['sucursales'] ?? [])->contains(fn ($r) => !empty($r['ventanas_fecha']) || !empty($r['horario_habitual_texto']));
            $grounding['must_mention_hours'] = !isset($toolResults['requiere_aclaracion']) && $hasScheduleInfo;
        }

        if (isset($toolResults['requiere_aclaracion']['hora_ambigua'])) {
            $this->addTimeTokens((string) $toolResults['requiere_aclaracion']['hora_ambigua'], $grounding['hours'], $grounding['exact_times']);
        }

        $grounding['prices'] = array_values(array_unique($grounding['prices']));
        $grounding['percentages'] = array_values(array_unique($grounding['percentages']));
        $grounding['hours'] = array_values(array_unique($grounding['hours']));
        $grounding['exact_times'] = array_values(array_unique($grounding['exact_times']));

        $hasInteractiveBranches = !empty($toolResults['consulta_productos']['menu_interactivo_adjunto']);
        if ($hasInteractiveBranches) {
            $grounding['forbid_branch_names'] = true;
        }
        $singleBranchScoped = !empty($toolResults['consulta_sucursales']['sucursal_especifica'])
            || !empty($toolResults['consulta_productos']['sucursal']);
        if ($singleBranchScoped || $hasInteractiveBranches) {
            $allowedText = $hasInteractiveBranches
                ? $this->language->normalize($sanitizedQuery)
                : $this->language->normalize($json . ' ' . $sanitizedQuery);
            $sharedWords = ['santidad', 'divina', 'farmacia', 'farmacias', 'sucursal', 'matriz', 'parque', 'mercado', 'union', 'oruro'];
            $forbidden = [];
            foreach ($this->directory->active() as $branch) {
                $normName = $this->language->normalize((string) $branch->nombre);
                foreach (preg_split('/[^a-z0-9]+/', $normName, -1, PREG_SPLIT_NO_EMPTY) as $tok) {
                    if (strlen($tok) >= 5 && !in_array($tok, $sharedWords, true) && !preg_match('/\b' . preg_quote($tok, '/') . '\b/', $allowedText)) {
                        $forbidden[] = $tok;
                    }
                }
                if (str_contains($normName, 'casa matriz') && !str_contains($allowedText, 'casa matriz')) {
                    $forbidden[] = 'casa matriz';
                }
            }
            $grounding['forbidden_branch_tokens'] = array_values(array_unique($forbidden));
        }

        return $grounding;
    }

    private function emptyGrounding(string $sanitizedQuery): array
    {
        $prices = [];
        $hours = [];
        $exactTimes = [];
        if (preg_match_all('/(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\b|bolivianos?\b)/iu', $sanitizedQuery, $bm)) {
            foreach ($bm[1] as $b) {
                $prices[] = round((float) str_replace(',', '.', $b), 2);
            }
        }
        $this->extractScheduleTimes($sanitizedQuery, $hours, $exactTimes);

        return [
            'prices' => array_values(array_unique($prices)),
            'price_allowed' => !empty($prices),
            'percentages' => [],
            'hours' => array_values(array_unique($hours)),
            'exact_times' => array_values(array_unique($exactTimes)),
            'checked_open' => false,
            'any_open' => false,
            'has_unverified_hours' => false,
            'checked_stock' => false,
            'any_stock' => false,
            'queried_promotions' => false,
            'branch_tokens' => [],
            'forbidden_branch_tokens' => [],
            'forbid_branch_names' => false,
            'requires_branch_mention' => false,
            'product_tokens' => [],
            'requires_product_mention' => false,
            'requires_price_bs' => false,
            'stock_branch_tokens' => [],
            'all_branches_24h' => false,
            'must_mention_hours' => false,
            'urls' => [],
            'phones' => [],
        ];
    }

    private function extractScheduleTimes(string $text, array &$hours, array &$exactTimes): void
    {
        if (preg_match_all('/\b([01]?\d|2[0-4]):([0-5]\d)\b/u', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $this->addTimeTokens("{$m[1]}:{$m[2]}", $hours, $exactTimes);
            }
        }
        if (preg_match_all('/(?:(?<!:)\b(\d{1,2})|\b(\d{1,2}):[0-5]\d)\s*(?:a\.?\s*m\.?|p\.?\s*m\.?|horas?|hrs?|h\b)/iu', $text, $hm, PREG_SET_ORDER)) {
            foreach ($hm as $match) {
                $rawH = $match[1] !== '' ? $match[1] : $match[2];
                $h = (int) $rawH;
                if ($h >= 0 && $h <= 24) {
                    $this->addHourEquivalents($h, $hours);
                }
            }
        }
    }

    private function addTimeTokens(string $hhmm, array &$hours, array &$exactTimes): void
    {
        if (preg_match('/^(\d{1,2}):(\d{2})$/', trim($hhmm), $m)) {
            $h = (int) $m[1];
            $min = $m[2];
            $this->addHourEquivalents($h, $hours);
            $exactTimes[] = sprintf('%02d:%s', $h, $min);
            $exactTimes[] = sprintf('%02d:%s', $h % 12 === 0 ? 12 : $h % 12, $min);
        }
    }

    private function addHourEquivalents(int $h, array &$hours): void
    {
        $hours[] = $h;
        if ($h === 0 || $h === 24) {
            $hours[] = 0;
            $hours[] = 12;
            $hours[] = 24;
        } elseif ($h > 12 && $h < 24) {
            $hours[] = $h - 12;
        } elseif ($h >= 1 && $h < 12) {
            $hours[] = $h + 12;
        }
    }

    private function buildHumanReadableSummary(array $toolResults, array $plan): array
    {
        if (isset($plan['ai_facts']) && is_array($plan['ai_facts'])) {
            return $plan['ai_facts'];
        }
        $summary = [];
        if (isset($toolResults['promociones'])) {
            $total = $toolResults['promociones']['total_vigentes'] ?? 0;
            $summary['promociones'] = $total > 0
                ? collect($toolResults['promociones']['lista'])->map(fn ($p) => "{$p['nombre']} ({$p['porcentaje']}%) · {$p['sucursales']}")->implode(' | ')
                : 'Sin promociones generales vigentes registradas.';
        }
        if (isset($toolResults['consulta_productos'])) {
            $cp = $toolResults['consulta_productos'];
            if (!empty($cp['producto'])) {
                $parts = [$cp['producto']];
                if (!empty($cp['sucursal'])) {
                    $parts[] = 'Sucursal: ' . $cp['sucursal'];
                }
                if (array_key_exists('disponible_en_sucursal', $cp)) {
                    $parts[] = $cp['disponible_en_sucursal'] ? 'En stock' : 'Sin stock en sucursal';
                } elseif (!empty($cp['agotado_en_todas_las_sucursales'])) {
                    $parts[] = 'Sin stock disponible en sucursales';
                } elseif (!empty($cp['sucursales_con_stock'])) {
                    $parts[] = 'Stock en: ' . implode(', ', $cp['sucursales_con_stock']);
                }
                if (!empty($cp['precio_bs'])) {
                    $parts[] = 'Bs ' . $cp['precio_bs'];
                }
                $summary['producto'] = implode(' · ', $parts);
            }
        }
        if (isset($toolResults['consulta_sucursales']['sucursales'])) {
            foreach (array_slice($toolResults['consulta_sucursales']['sucursales'], 0, 5) as $idx => $b) {
                $parts = [];
                if (array_key_exists('abierta_en_consulta', $b)) {
                    $state = $b['abierta_en_consulta'] === true ? 'Abierta'
                        : ($b['abierta_en_consulta'] === false ? 'Cerrada' : 'Horario referencial');
                    $sched = !empty($b['ventanas_fecha']) ? implode(', ', $b['ventanas_fecha']) : ($b['horario_habitual_texto'] ?? 'Por confirmar');
                    $parts[] = "$state ($sched)";
                }
                if (!empty($b['direccion'])) {
                    $parts[] = $b['direccion'];
                }
                $summary['sucursal_' . ($idx + 1)] = $b['nombre'] . ($parts ? ': ' . implode(' · ', $parts) : '');
            }
        }
        if (isset($toolResults['requiere_aclaracion'])) {
            $summary['aclaracion'] = $toolResults['requiere_aclaracion']['instruccion']
                ?? (is_string($toolResults['requiere_aclaracion']) ? $toolResults['requiere_aclaracion'] : 'Solicitar aclaración al cliente.');
        }

        return $summary ?: WhatsAppAiDraft::facts($plan);
    }
}
