<?php

namespace App\Services;

use App\Models\SupportCase;
use App\Models\SupportMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MessengerReplies
{
    public function reserve(SupportCase $case, int $userId, string $requestId, string $text, ?UploadedFile $image): array
    {
        abort_unless($case->source === 'messenger', 422, 'El caso no pertenece a Messenger.');
        $key = hash('sha256', "out:{$case->id}:{$userId}:{$requestId}");
        $hash = $image ? hash_file('sha256', $image->getPathname()) : null;
        $existing = $case->messages()->where('messenger_event_key', $key)->first();
        if ($existing) {
            abort_unless($existing->text === $text && ($existing->payload['upload_hash'] ?? null) === $hash,
                409, 'La solicitud ya se usó para otro mensaje.');
            return [$existing, null];
        }

        abort_unless($case->mode === 'manual' && $case->status !== 'resolved' && ($case->agencia_id || $userId === 1),
            422, 'Reabre la atención manual para responder.');
        $page = (string) config('services.messenger_webhook.page_id');
        $recipient = (string) $case->messenger_recipient;
        abort_unless(ctype_digit($page) && ctype_digit($recipient) &&
            hash('sha256', $page . ':' . $recipient) === $case->messenger_thread_key &&
            filled(config('services.messenger_webhook.page_access_token')), 503, 'Revisa la página y el token de Messenger.');

        $last = $case->messages()->where('author', 'customer')->latest('id')->first();
        abort_unless(($last?->payload['messenger_timestamp'] ?? 0) > now()->timestamp - 86400,
            422, 'Se necesita un nuevo mensaje del cliente para responder por Messenger dentro de las 24 horas.');

        $payload = ['messenger_state' => 'sending'];
        if ($image) {
            $payload['upload_hash'] = $hash;
            $payload['media'] = ['id' => 'messenger-' . Str::uuid(), 'mime' => $image->getMimeType(), 'kind' => 'image'];
        }
        $reply = $case->messages()->make([
            'author' => 'agent', 'user_id' => $userId, 'text' => $text, 'payload' => $payload,
        ]);
        $reply->messenger_event_key = $key;
        $reply->save();

        return [$reply, $recipient];
    }

    public function canAutomate(SupportCase $case): bool
    {
        if ($case->source !== 'messenger' || $case->mode !== 'bot' || $case->status === 'resolved'
            || !app(AIIntentService::class)->settings()['messenger_enabled']) {
            return false;
        }
        $page = (string) config('services.messenger_webhook.page_id');
        $recipient = (string) $case->messenger_recipient;
        if (!ctype_digit($page) || !ctype_digit($recipient) || empty(config('services.messenger_webhook.page_access_token'))
            || hash('sha256', "$page:$recipient") !== $case->messenger_thread_key) {
            return false;
        }
        $last = $case->messages()->where('author', 'customer')->latest('id')->first();
        return ($last?->payload['messenger_timestamp'] ?? 0) > now()->timestamp - 86400;
    }

    public function format(array $replies, array $plan, bool $handoff, ?string $choice): array
    {
        $parts = [];
        $photo = $plan['product_image'] ?? null;
        if ($photo && filter_var($photo, FILTER_VALIDATE_URL) && str_starts_with($photo, 'https://')) {
            $parts[] = ['', null, $photo];
        }
        $productId = count($plan['products'] ?? []) === 1 ? (int) $plan['products'][0] : null;
        foreach ($replies as $index => $reply) {
            $interactive = $reply[1] ?? [];
            $text = ($interactive['type'] ?? null) === 'button' ? ($interactive['body']['text'] ?? $reply[0]) : $reply[0];
            $options = array_column($interactive['action']['buttons'] ?? [], 'reply');
            foreach ($interactive['action']['sections'] ?? [] as $section) {
                array_push($options, ...$section['rows']);
            }
            $ids = array_column($options, 'id');
            if (in_array('support:greet:products', $ids, true) || in_array('support:menu:1', $ids, true)) {
                $this->card($parts, $text, []);
                $parts[] = $this->carousel([
                    $this->panel('Consultas frecuentes', 'Busca un producto o encuentra tu sucursal. Desliza para ver más.', [
                        'support:greet:products' => 'Consultar producto',
                        'support:greet:branches' => 'Ver sucursales',
                        'support:greet:hours' => 'Ver horarios',
                    ]) + $this->cover('consultas'),
                    $this->panel('Promociones y ayuda', 'Conoce las ofertas o consulta con un profesional farmacéutico.', [
                        'support:product:promotions' => 'Ver promociones',
                        'support:product:pharmacist' => 'Hablar Farmacéutico',
                        'support:greet:complaints' => 'Reclamos',
                    ]) + $this->cover('atencion'),
                    [
                        'title' => 'Santidad Divina en línea',
                        'subtitle' => 'Compra en la web, descarga la app o síguenos en Facebook.',
                        'buttons' => [
                            ['type' => 'web_url', 'title' => 'Tienda en línea', 'url' => 'https://farmaciasantidaddivina.com/'],
                            ['type' => 'web_url', 'title' => 'App para Android', 'url' => 'https://play.google.com/store/apps/details?id=com.adimer.san2'],
                            ['type' => 'web_url', 'title' => 'Ver Facebook', 'url' => 'https://www.facebook.com/' . config('services.messenger_webhook.page_id')],
                        ],
                    ] + $this->cover('en-linea'),
                ]);
                return $parts;
            }

            $last = $index === array_key_last($replies);
            $buttons = [];
            if ($productId && !$handoff && $last && empty($plan['context']['pending_promo'])
                && empty($plan['select_branch_for_order']) && (!$ids || str_starts_with($ids[0], 'support:branch:'))) {
                if (($plan['context']['pending'] ?? null) === 'product_branch' && isset($plan['stock_branch_count'])) {
                    $text = $this->productSummary($productId, $plan);
                }
                if ($choice !== "support:price:$productId" && !preg_match('/\bBs\.?\s*\d/u', $text)) {
                    $buttons["support:price:$productId"] = 'Precio';
                }
                if (empty($plan['availability_directory'])) {
                    $quantity = max(1, (int) ($plan['context']['quantity'] ?? 1));
                    $buttons["support:stock:$productId:$quantity"] = 'Disponibilidad';
                }
                $buttons['support:menu:4'] = 'Asesor';
            } elseif ($options) {
                $products = str_starts_with($options[0]['id'], 'support:prod:');
                $body = $products ? 'Elige una presentación' : $text;
                foreach ($options as $i => $option) {
                    $title = $option['title'];
                    if ($products) {
                        $name = $option['description'] ?? $title;
                        $body .= "\n\n" . ($i + 1) . ". $name · $title";
                        $title = ($i + 1) . ' · ' . $name;
                    }
                    $buttons[$option['id']] = $title;
                }
                $this->card($parts, $body, $buttons);
                continue;
            } elseif (!$handoff && $last) {
                $buttons['support:menu:4'] = 'Hablar con alguien';
            }
            $this->card($parts, $text, $buttons);
        }
        return $parts;
    }

    private function productSummary(int $id, array $plan): string
    {
        $context = $plan['context'];
        $quantity = max(1, (int) ($context['quantity'] ?? 1));
        $count = $plan['stock_branch_count'];
        $text = $plan['stock_product_name'];
        if ($count) {
            $text .= "\n✅ Disponible en " . ($count === 1 ? '1 sucursal' : "$count sucursales");
            if ($quantity > 1) {
                $text .= " para $quantity unidades";
            }
        }
        if (!empty($context['pending_price'])) {
            $catalog = app(WhatsAppProductCatalog::class);
            $product = $catalog->find($id);
            $price = $product ? ($catalog->pricingDetails($product)['precio_final_bs'] ?? null) : null;
            $text .= $price ? "\n💰 Precio: Bs $price" : "\nEl equipo puede confirmarte el precio.";
        }
        return $text;
    }

    private function cover(string $name): array
    {
        $path = "messenger/{$name}.jpg";
        return is_file(public_path($path)) ? ['image_url' => secure_asset($path)] : [];
    }

    private function panel(string $title, string $subtitle, array $buttons): array
    {
        return ['title' => $title, 'subtitle' => $subtitle, 'buttons' => $this->postbacks($buttons)];
    }

    private function postbacks(array $buttons): array
    {
        $actions = [];
        foreach ($buttons as $id => $label) {
            $actions[] = ['type' => 'postback', 'payload' => $id,
                'title' => mb_strlen($label) > 20 ? mb_substr($label, 0, 19) . '…' : $label];
        }
        return $actions;
    }

    private function carousel(array $elements): array
    {
        return [implode(' · ', array_column($elements, 'title')), ['type' => 'messenger_carousel', 'elements' => $elements], null];
    }

    private function card(array &$parts, string $text, array $buttons): void
    {
        $text = trim(str_replace('*', '', $text));
        while (mb_strlen($text) > 1800) {
            $cut = mb_strrpos(mb_substr($text, 0, 1800), "\n") ?: 1800;
            $parts[] = [mb_substr($text, 0, $cut), null, null];
            $text = ltrim(mb_substr($text, $cut));
        }
        if (!$buttons) {
            $parts[] = [$text, null, null];
            return;
        }
        if (count($buttons) > 1) {
            if (count($buttons) <= 3 && mb_strlen($text) <= 600) {
                $parts[] = [$text, ['type' => 'messenger_buttons', 'buttons' => $this->postbacks($buttons)], null];
                return;
            }
            $parts[] = [$text, null, null];
            $groups = array_chunk($buttons, 3, true);
            $panels = [];
            foreach ($groups as $index => $group) {
                $title = count($groups) === 1 ? '¿Cómo deseas continuar?' : 'Opciones ' . ($index + 1) . ' de ' . count($groups);
                $panels[] = $this->panel($title, $index < count($groups) - 1 ? 'Desliza para ver más opciones.' : 'Toca una opción para continuar.', $group);
            }
            foreach (array_chunk($panels, 10) as $elements) {
                $parts[] = $this->carousel($elements);
            }
            return;
        }
        $menu = ['type' => 'button'];
        foreach ($buttons as $id => $title) {
            $menu['action']['buttons'][] = ['type' => 'reply', 'reply' => [
                'id' => $id, 'title' => mb_strlen($title) > 20 ? mb_substr($title, 0, 19) . '…' : $title,
            ]];
        }
        $parts[] = [$text, $menu, null];
    }

    public function send(SupportMessage $reply, string $recipient, ?UploadedFile $image): array
    {
        $page = config('services.messenger_webhook.page_id');
        $url = "https://graph.facebook.com/v27.0/{$page}/messages";
        $client = Http::withToken(config('services.messenger_webhook.page_access_token'))
            ->withoutRedirecting()->connectTimeout(5)->timeout($reply->author === 'bot' ? 8 : 20);
        $body = ['messaging_type' => 'RESPONSE', 'recipient' => ['id' => $recipient]];
        $stage = 'storage';
        try {
            if ($image) {
                $media = $reply->payload['media'];
                $bytes = $image->get();
                if (!Storage::disk('local')->put("messenger/{$reply->support_case_id}/{$media['id']}", $bytes)) {
                    return ['messenger_state' => 'failed', 'storage_error' => true];
                }
                $name = $media['mime'] === 'image/png' ? 'imagen.png' : 'imagen.jpg';
                $client->attach('filedata', $bytes, $name, ['Content-Type' => $media['mime']]);
                $body['recipient'] = json_encode($body['recipient'], JSON_THROW_ON_ERROR);
                $body['message'] = '{"attachment":{"type":"image","payload":{}}}';
            } elseif ($reply->author === 'bot' && !empty($reply->payload['image'])) {
                $body['message'] = ['attachment' => ['type' => 'image', 'payload' => ['url' => $reply->payload['image']]]];
            } elseif ($reply->author === 'bot' && ($reply->payload['interactive']['type'] ?? null) === 'messenger_buttons') {
                $body['message'] = ['attachment' => ['type' => 'template', 'payload' => [
                    'template_type' => 'button', 'text' => $reply->text, 'buttons' => $reply->payload['interactive']['buttons'],
                ]]];
            } elseif ($reply->author === 'bot' && ($reply->payload['interactive']['type'] ?? null) === 'messenger_carousel') {
                $body['message'] = ['attachment' => ['type' => 'template', 'payload' => [
                    'template_type' => 'generic', 'elements' => $reply->payload['interactive']['elements'],
                ]]];
            } else {
                $body['message'] = ['text' => $reply->text];
                foreach ($reply->payload['interactive']['action']['buttons'] ?? [] as $button) {
                    $body['message']['quick_replies'][] = [
                        'content_type' => 'text', 'title' => $button['reply']['title'], 'payload' => $button['reply']['id'],
                    ];
                }
            }

            // A timeout can occur after delivery. Never retry the POST automatically.
            $stage = 'send';
            $response = $client->post($url, $body);
            $mid = $response->json('message_id');
            if ($response->successful() && is_string($mid) && $mid !== '') {
                return ['messenger_state' => 'accepted', 'messenger_mid' => $mid];
            }
            $code = (int) $response->json('error.code');
            Log::warning('Messenger send', ['reply' => $reply->id, 'status' => $response->status(), 'code' => $code]);
            return ['messenger_state' => $response->clientError() && $code ? 'failed' : 'unknown', 'code' => $code];
        } catch (\Throwable $error) {
            Log::warning('Messenger reply', ['reply' => $reply->id, 'stage' => $stage, 'type' => get_class($error)]);
            return $stage === 'storage' ? ['messenger_state' => 'failed', 'storage_error' => true] : ['messenger_state' => 'unknown'];
        }
    }
}
