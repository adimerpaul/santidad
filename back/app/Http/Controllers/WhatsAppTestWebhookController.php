<?php

namespace App\Http\Controllers;

use App\Models\SupportCase;
use App\Services\SupportRealtime;
use App\Services\WhatsAppSupportBot;
use App\Services\CloudflareWhatsAppDispatcher;
use App\Models\SupportMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use JsonException;

class WhatsAppTestWebhookController extends Controller
{
    private const UNKNOWN_CONTACT = 'Contacto de WhatsApp';

    public function verify(Request $request): Response
    {
        $expected = (string) config('services.whatsapp_webhook.verify_token');
        abort_if($expected === '', 503);

        // PHP convierte los puntos de hub.mode, hub.verify_token y hub.challenge en guiones bajos.
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        abort_unless(
            $request->query('hub_mode') === 'subscribe' &&
            is_string($token) && hash_equals($expected, $token),
            403
        );
        abort_unless(is_string($challenge) && $challenge !== '', 400);

        return response($challenge, 200, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }

    public function receive(Request $request, SupportRealtime $realtime, WhatsAppSupportBot $bot): Response
    {
        $secret = (string) config('services.whatsapp_webhook.app_secret');
        $phoneId = (string) config('services.whatsapp_webhook.test_phone_number_id');
        abort_if($secret === '' || $phoneId === '', 503);

        $body = $request->getContent();
        $signature = 'sha256=' . hash_hmac('sha256', $body, $secret);
        abort_unless(hash_equals($signature, (string) $request->header('X-Hub-Signature-256')), 403);

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400);
        }

        abort_unless(
            ($payload['object'] ?? null) === 'whatsapp_business_account' &&
            is_array($payload['entry'] ?? null),
            400
        );

        [$cases, $botInputs] = $this->storeTestEvents($payload['entry'], $phoneId, $bot->enabled());
        $realtime->notify($cases);
        if ($botInputs) {
            app()->terminating(function () use ($bot, $botInputs) {
                foreach ($botInputs as $caseId => [$inboundId, $choice, $location]) {
                    if (!app(CloudflareWhatsAppDispatcher::class)->dispatch($caseId, $inboundId, $choice, $location)) {
                        $bot->respond($caseId, $inboundId, $choice, $location);
                    }
                }
            });
        }

        return response('EVENT_RECEIVED', 200, ['Content-Type' => 'text/plain']);
    }

    private function storeTestEvents(array $entries, string $phoneId, bool $botEnabled): array
    {
        $events = [];
        $cases = [];
        $botInputs = [];
        $receivedAt = now();
        foreach ($entries as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                $field = $change['field'] ?? null;
                if (($value['metadata']['phone_number_id'] ?? null) !== $phoneId ||
                    !in_array($field, ['messages', 'smb_message_echoes'], true)) {
                    continue;
                }

                $fromApp = $field === 'smb_message_echoes';
                $messages = $value[$fromApp ? 'message_echoes' : 'messages'] ?? [];
                foreach ((array) $messages as $message) {
                    $event = $this->testEvent($phoneId, $fromApp ? 'echo' : 'message', $message['id'] ?? null, $receivedAt);
                    if ($event === null) {
                        continue;
                    }

                    $contact = $message[$fromApp ? 'to' : 'from'] ?? null;
                    $type = $message['type'] ?? null;
                    $reply = !$fromApp && $type === 'interactive' ? match (data_get($message, 'interactive.type')) {
                        'list_reply' => data_get($message, 'interactive.list_reply'),
                        'button_reply' => data_get($message, 'interactive.button_reply'),
                        default => null,
                    } : null;
                    if (!$fromApp && $type === 'button') {
                        $reply = ['id' => data_get($message, 'button.payload'), 'title' => data_get($message, 'button.text')];
                    }
                    $choice = $reply['id'] ?? null;
                    $choice = is_string($choice) && preg_match(
                        '/\Asupport:(?:menu:[1-4]|branch:[1-9][0-9]{0,17}|prod:[1-9][0-9]{0,17}|greet:(?:branches|hours|products|complaints|store|android)|product:(?:pharmacist|branches|hours|promotions))\z/',
                        $choice
                    ) ? $choice : null;
                    $location = !$fromApp && $type === 'location' ? $this->location($message['location'] ?? null) : null;
                    $mediaText = $this->mediaDescription($type, $message);
                    $mediaPayload = $mediaText !== null ? $this->extractMediaPayload($type, $message) : null;
                    if (!$fromApp && $mediaText !== null && $choice === null) {
                        $choice = 'support:media:' . $type;
                    }
                    $text = $location !== null
                        ? 'Ubicación compartida'
                        : ($mediaText ?? ($choice !== null ? ($reply['title'] ?? null) : data_get($message, 'text.body')));
                    if (($type !== 'text' && $choice === null && $location === null && $mediaText === null) || !is_string($text) || trim($text) === '' ||
                        !is_string($contact) || trim($contact) === '' ||
                        ($fromApp && !preg_match('/\A[1-9][0-9]{5,14}\z/', $contact))) {
                        $events[$event['event_key']] = $event;
                        continue;
                    }

                    $name = $this->customerName((array) ($value['contacts'] ?? []), $contact);
                    $stored = $this->storeInboxMessage($event, $contact, $name, $text, $message['timestamp'] ?? null, $botEnabled, $mediaPayload, $choice, $location);
                    if ($stored === null) {
                        continue;
                    }
                    [$case, $inboundId, $messageId] = $stored;
                    $cases[$case->id] = [
                        'id' => $case->id,
                        'branch' => $case->agencia_id === null ? null : (int) $case->agencia_id,
                        'message_ids' => [...($cases[$case->id]['message_ids'] ?? []), $messageId],
                    ];
                    if ($inboundId !== null) {
                        $botInputs[$case->id] = [$inboundId, $choice, $location];
                    }
                }

                if ($fromApp) {
                    continue;
                }
                foreach ((array) ($value['statuses'] ?? []) as $status) {
                    $state = $status['status'] ?? null;
                    if (is_string($state) && preg_match('/\A[a-z_]{1,32}\z/', $state)) {
                        $event = $this->testEvent($phoneId, 'status:' . $state, $status['id'] ?? null, $receivedAt);
                        if ($event !== null) {
                            $events[$event['event_key']] = $event;
                        }
                    }
                }
            }
        }

        foreach (array_chunk($events, 100) as $batch) {
            DB::table('whatsapp_test_events')->upsert($batch, ['event_key'], ['event_key']);
        }

        return [$cases, $botInputs];
    }

    private function location(mixed $location): ?array
    {
        if (!is_array($location) || !is_numeric($location['latitude'] ?? null) || !is_numeric($location['longitude'] ?? null)) {
            return null;
        }
        $lat = (float) $location['latitude'];
        $lng = (float) $location['longitude'];

        return is_finite($lat) && is_finite($lng) && abs($lat) <= 90 && abs($lng) <= 180 ? [$lat, $lng] : null;
    }

    private function mediaDescription(mixed $type, array $message): ?string
    {
        if (!is_string($type) || !in_array($type, ['image', 'audio', 'voice', 'document', 'video'], true)) {
            return null;
        }
        $caption = data_get($message, "$type.caption");
        $cleanCaption = is_string($caption) && trim($caption) !== '' ? mb_substr(trim($caption), 0, 280) : null;

        return match ($type) {
            'image' => $cleanCaption ? "📷 Imagen recibida: $cleanCaption" : '📷 Imagen recibida (consulta o receta)',
            'audio', 'voice' => '🎤 Nota de voz recibida',
            'document' => $cleanCaption ? "📄 Documento recibido: $cleanCaption" : '📄 Documento recibido',
            'video' => $cleanCaption ? "🎥 Video recibido: $cleanCaption" : '🎥 Video recibido',
        };
    }

    private function extractMediaPayload(mixed $type, array $message): ?array
    {
        if (!is_string($type) || !in_array($type, ['image', 'audio', 'voice', 'document', 'video'], true)) {
            return null;
        }
        $node = is_array($message[$type] ?? null) ? $message[$type] : [];
        $mediaId = trim((string) ($node['id'] ?? ''));
        if (!preg_match('/\A[a-zA-Z0-9_-]{4,128}\z/', $mediaId)) {
            return null;
        }
        $mime = strtolower(trim(explode(';', (string) ($node['mime_type'] ?? ''))[0]));
        $filename = isset($node['filename']) && is_string($node['filename'])
            ? mb_substr(preg_replace('/[^\p{L}\p{N}._ -]+/u', '', trim($node['filename'])), 0, 120)
            : null;

        return array_filter([
            'kind' => $type === 'voice' ? 'audio' : $type,
            'id' => $mediaId,
            'mime' => $mime !== '' ? $mime : null,
            'filename' => $filename !== '' ? $filename : null,
            'voice' => ($type === 'voice' || !empty($node['voice'])) ? true : null,
        ], fn ($v) => $v !== null);
    }

    private function testEvent(string $phoneId, string $kind, mixed $id, \DateTimeInterface $receivedAt): ?array
    {
        if (!is_string($id) || $id === '') {
            return null;
        }

        return [
            'event_key' => hash('sha256', $phoneId . ':' . $kind . ':' . $id),
            'phone_number_id' => $phoneId,
            'kind' => $kind,
            'received_at' => $receivedAt,
        ];
    }

    private function customerName(array $contacts, string $sender): string
    {
        foreach ($contacts as $contact) {
            $name = data_get($contact, 'profile.name');
            if (($contact['wa_id'] ?? null) === $sender && is_string($name) && trim($name) !== '') {
                return mb_substr(trim($name), 0, 160);
            }
        }

        return self::UNKNOWN_CONTACT;
    }

    private function storeInboxMessage(
        array $event,
        string $contact,
        string $name,
        string $text,
        mixed $timestamp,
        bool $botEnabled,
        ?array $mediaPayload = null,
        ?string $choice = null,
        ?array $location = null,
    ): ?array {
        return DB::transaction(function () use ($event, $contact, $name, $text, $timestamp, $botEnabled, $mediaPayload, $choice, $location) {
            // El registro del evento y el mensaje se confirman juntos para admitir reintentos de Meta.
            if (!DB::table('whatsapp_test_events')->insertOrIgnore($event)) {
                $message = SupportMessage::where('whatsapp_event_key', $event['event_key'])->first();
                $case = $message ? SupportCase::find($message->support_case_id) : null;
                $canRetryBot = $case && $message->author === 'customer' && $botEnabled && (
                    $case->mode === 'bot'
                    || app(\App\Services\WhatsAppOrderIntake::class)->canAnswerPostOrderMessage($case, $message->text, $choice, $location)
                );
                return $canRetryBot ? [$case, $message->id, $message->id] : null;
            }

            $threadKey = hash('sha256', $event['phone_number_id'] . ':' . $contact);
            $receivedAt = $event['received_at'];
            $fromApp = $event['kind'] === 'echo';
            $vendorDir = app(\App\Services\SupportVendorDirectory::class);
            $vendor = $vendorDir->findByPhone($contact);
            $isOrderTemplate = $fromApp && \App\Services\SupportVendorDirectory::isPurchaseOrderMessage($text);
            $isVendorChat = $vendor !== null || $isOrderTemplate;
            $hasVendorCol = \App\Services\SupportVendorDirectory::hasVendorColumn();

            $initialName = $name;
            if ($vendor && trim((string) $vendor->nombre) !== '') {
                $initialName = mb_substr(trim((string) $vendor->nombre), 0, 160);
            } elseif ($isOrderTemplate && ($orderVendorName = \App\Services\SupportVendorDirectory::extractVendorNameFromOrderText($text))) {
                $initialName = $orderVendorName;
            }

            $upsertRow = [
                'whatsapp_thread_key' => $threadKey,
                'customer_name' => $initialName,
                'source' => 'whatsapp',
                'mode' => ($botEnabled && !$fromApp && !$isVendorChat) ? 'bot' : 'manual',
                'created_at' => $receivedAt,
                'updated_at' => $receivedAt,
            ];
            if ($hasVendorCol && $isVendorChat) {
                $upsertRow['is_vendor'] = true;
                $upsertRow['vendedor_id'] = $vendor?->id;
            }
            DB::table('support_cases')->upsert([$upsertRow], ['whatsapp_thread_key'], ['whatsapp_thread_key']);

            $case = SupportCase::where('whatsapp_thread_key', $threadKey)->lockForUpdate()->firstOrFail();
            $deliverToBot = false;

            if ($isVendorChat || ($hasVendorCol && $case->is_vendor)) {
                if ($hasVendorCol) {
                    $case->is_vendor = true;
                    if ($vendor) {
                        $case->vendedor_id = $vendor->id;
                    }
                }
                if ($vendor && trim((string) $vendor->nombre) !== '') {
                    $case->customer_name = mb_substr(trim((string) $vendor->nombre), 0, 160);
                } elseif ($isOrderTemplate && $case->customer_name === self::UNKNOWN_CONTACT && ($orderVendorName = \App\Services\SupportVendorDirectory::extractVendorNameFromOrderText($text))) {
                    $case->customer_name = $orderVendorName;
                } elseif (!$fromApp && $case->customer_name === self::UNKNOWN_CONTACT) {
                    $case->customer_name = $name;
                }

                $case->agencia_id = null;
                $case->mode = 'manual';
                $case->whatsapp_bot_step = null;
                $case->whatsapp_context = null;
                $case->whatsapp_context_expires_at = null;
                $case->whatsapp_indicator = 'human';
                $case->whatsapp_handoff_reason = 'Conversación con vendedor / proveedor';

                if (!$fromApp) {
                    $sentAt = filter_var($timestamp, FILTER_VALIDATE_INT);
                    $validTimestamp = preg_match('/\A[1-9][0-9]{5,14}\z/', $contact) && $sentAt > 0
                        && $sentAt <= $receivedAt->getTimestamp() + 60;
                    if ($validTimestamp && $sentAt > $case->whatsapp_last_inbound) {
                        $case->whatsapp_recipient = $contact;
                        $case->whatsapp_phone_id = $event['phone_number_id'];
                        $case->whatsapp_last_inbound = min($sentAt, $receivedAt->getTimestamp());
                    }
                    if ($case->status === 'resolved') {
                        $case->status = 'open';
                    }
                } else {
                    if (!$case->whatsapp_recipient && preg_match('/\A[1-9][0-9]{5,14}\z/', $contact)) {
                        $case->whatsapp_recipient = $contact;
                        $case->whatsapp_phone_id = $event['phone_number_id'];
                    }
                    if (in_array($case->status, ['pending', 'resolved'], true)) {
                        $case->status = 'open';
                    }
                }

                $case->touch();
                $attrs = ['author' => $fromApp ? 'whatsapp_app' : 'customer', 'text' => $text];
                if ($mediaPayload !== null && SupportMessage::hasPayloadColumn()) {
                    $attrs['payload'] = ['media' => $mediaPayload];
                }
                $message = $case->messages()->make($attrs);
                $message->whatsapp_event_key = $event['event_key'];
                $message->save();

                return [$case, null, $message->id];
            }

            if (!$fromApp) {
                $sentAt = filter_var($timestamp, FILTER_VALIDATE_INT);
                $validTimestamp = preg_match('/\A[1-9][0-9]{5,14}\z/', $contact) && $sentAt > 0
                    && $sentAt <= $receivedAt->getTimestamp() + 60;
                $deliverToBot = $botEnabled && $validTimestamp && $sentAt >= $case->whatsapp_last_inbound;
                if ($validTimestamp && $sentAt > $case->whatsapp_last_inbound) {
                    $case->whatsapp_recipient = $contact;
                    $case->whatsapp_phone_id = $event['phone_number_id'];
                    $case->whatsapp_last_inbound = min($sentAt, $receivedAt->getTimestamp());
                }
                $intake = app(\App\Services\WhatsAppOrderIntake::class)->detect($text);
                $alreadyHandledIntake = false;
                if ($intake !== null && $case->status !== 'resolved') {
                    if (($intake['kind'] ?? null) === 'order' && !empty($intake['order_id']) && (int) $case->order_id === (int) $intake['order_id']) {
                        $alreadyHandledIntake = true;
                    } elseif (
                        ($intake['kind'] ?? null) === 'branch_consultation'
                        && $case->mode === 'manual'
                        && !empty($intake['branch_id'])
                        && (int) $case->agencia_id === (int) $intake['branch_id']
                        && $case->messages()->where('author', 'bot')->where('created_at', '>=', now()->subHours(2))->exists()
                    ) {
                        $alreadyHandledIntake = true;
                    }
                }
                if ($intake !== null && !$alreadyHandledIntake) {
                    app(\App\Services\WhatsAppOrderIntake::class)->applyToCase($case, $intake, $name, $deliverToBot);
                } else {
                    if ($case->status === 'resolved') {
                        $cutoff = \Illuminate\Support\Carbon::parse($receivedAt)->subHours(12);
                        $hadRecentHumanReply = $case->messages()
                            ->whereIn('author', ['agent', 'whatsapp_app'])
                            ->where('created_at', '>=', $cutoff)
                            ->exists();
                        $reopenWithBot = $botEnabled && (
                            !$hadRecentHumanReply
                            || ($case->updated_at && \Illuminate\Support\Carbon::parse($case->updated_at)->lt($cutoff))
                        );
                        if ($reopenWithBot) {
                            $case->status = 'pending';
                            $case->mode = 'bot';
                            $case->agencia_id = null;
                            $case->order_id = null;
                            $case->whatsapp_bot_step = null;
                            $case->whatsapp_context = null;
                            $case->whatsapp_context_expires_at = null;
                            $case->whatsapp_indicator = null;
                            $case->whatsapp_handoff_reason = null;
                        } else {
                            $case->status = $case->agencia_id ? 'open' : 'pending';
                            $case->mode = 'manual';
                        }
                    }
                    if ($case->customer_name === self::UNKNOWN_CONTACT) {
                        $case->customer_name = $name;
                    }
                }
            } elseif ($case->mode === 'bot') {
                $case->mode = 'manual';
                $case->whatsapp_bot_step = null;
                $case->whatsapp_context = null;
                $case->whatsapp_context_expires_at = null;
                $case->whatsapp_indicator = 'human';
                $case->whatsapp_handoff_reason = 'El equipo respondió desde WhatsApp Business';
            }
            if ($deliverToBot && $case->mode === 'bot' && $intake === null && $choice === null && $location === null) {
                $shipping = app(\App\Services\WhatsAppInterdepartmentalShipping::class)->detect($text);
                if ($shipping !== null) {
                    $memory = $case->whatsapp_context_expires_at?->isPast() ? [] : ($case->whatsapp_context ?? []);
                    $memory['pending_external_shipping'] = $shipping + ['until' => now()->addMinutes(2)->timestamp];
                    $case->whatsapp_context = $memory;
                    $case->whatsapp_context_expires_at = now()->addHours(max(1, min(168, (int) config('services.whatsapp_webhook.context_hours', 48))));
                }
            }
            $case->touch();
            $attrs = ['author' => $fromApp ? 'whatsapp_app' : 'customer', 'text' => $text];
            if ($mediaPayload !== null && SupportMessage::hasPayloadColumn()) {
                $attrs['payload'] = ['media' => $mediaPayload];
            }
            $message = $case->messages()->make($attrs);
            $message->whatsapp_event_key = $event['event_key'];
            $message->save();

            $canAnswerPostOrder = $deliverToBot && $case->mode === 'manual'
                && app(\App\Services\WhatsAppOrderIntake::class)->canAnswerPostOrderMessage($case, $text, $choice, $location);
            if ($canAnswerPostOrder) {
                $existingCtx = is_array($case->whatsapp_context) ? $case->whatsapp_context : [];
                if (empty($existingCtx['post_order_assist']) || ($case->agencia_id && empty($existingCtx['order_branch_id']))) {
                    $existingCtx['post_order_assist'] = true;
                    if ($case->agencia_id) {
                        $existingCtx['order_branch_id'] = (int) $case->agencia_id;
                        if (empty($existingCtx['branch_id']) && empty($existingCtx['pending'])) {
                            $existingCtx['branch_id'] = (int) $case->agencia_id;
                            $existingCtx['branch_confirmed'] = true;
                        }
                    }
                    $case->whatsapp_context = $existingCtx;
                    $retention = max(1, min(168, (int) config('services.whatsapp_webhook.context_hours', 48)));
                    $case->whatsapp_context_expires_at = now()->addHours($retention);
                    $case->save();
                }
            }

            $inboundId = $deliverToBot && ($case->mode === 'bot' || $canAnswerPostOrder) ? $message->id : null;

            return [$case, $inboundId, $message->id];
        }, 3);
    }
}
