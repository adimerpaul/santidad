<?php

namespace App\Services;

use App\Models\SupportCase;
use Generator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class MessengerInbox
{
    public function __construct(private AIIntentService $ai) {}

    public function receive(array $entries, string $pageId): array
    {
        return DB::transaction(function () use ($entries, $pageId) {
            $changes = [];
            $automatic = $this->ai->settings()['messenger_enabled'] && filled(config('services.messenger_webhook.page_access_token'));

            foreach ($this->messages($entries, $pageId) as $incoming) {
                $threadKey = hash('sha256', $pageId . ':' . $incoming['sender']);
                $eventKey = hash('sha256', $threadKey . ':' . $incoming['id']);
                $now = now();

                DB::table('support_cases')->upsert([[
                    'messenger_thread_key' => $threadKey,
                    'messenger_recipient' => Crypt::encryptString($incoming['sender']),
                    'customer_name' => 'Contacto de Messenger',
                    'source' => 'messenger',
                    'status' => 'pending',
                    'mode' => $automatic ? 'bot' : 'manual',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]], ['messenger_thread_key'], ['messenger_thread_key']);

                $case = SupportCase::where('messenger_thread_key', $threadKey)->lockForUpdate()->firstOrFail();
                if ($case->messages()->where('messenger_event_key', $eventKey)->exists()) {
                    continue;
                }

                if ($case->status === 'resolved') {
                    $case->status = $case->agencia_id ? 'open' : 'pending';
                    $case->mode = $automatic ? 'bot' : 'manual';
                    $case->whatsapp_bot_step = $case->whatsapp_context = $case->whatsapp_context_expires_at = null;
                    $case->whatsapp_handoff_reason = $case->whatsapp_indicator = null;
                }
                if (!$automatic || !$incoming['timestamp'] || $incoming['timestamp'] <= now()->timestamp - 86400) {
                    $case->mode = 'manual';
                }
                $case->touch();

                $message = $case->messages()->make([
                    'author' => 'customer',
                    'text' => $incoming['text'] !== '' ? $incoming['text'] : 'Imagen adjunta',
                    'payload' => array_filter([
                        'messenger_images' => $incoming['images'],
                        'messenger_timestamp' => $incoming['timestamp'],
                        'messenger_choice' => $incoming['choice'],
                    ]) ?: null,
                ]);
                $message->messenger_event_key = $eventKey;
                $message->save();

                $changes[$case->id] ??= ['id' => $case->id, 'branch' => $case->agencia_id, 'message_ids' => []];
                $changes[$case->id]['message_ids'][] = $message->id;
            }

            return array_values($changes);
        }, 3);
    }

    private function messages(array $entries, string $pageId): Generator
    {
        foreach ($entries as $entry) {
            if (!is_array($entry) || ($entry['id'] ?? null) !== $pageId || !is_array($entry['messaging'] ?? null)) {
                continue;
            }

            foreach ($entry['messaging'] as $event) {
                $message = $event['message'] ?? null;
                $sender = $event['sender']['id'] ?? null;
                if (!is_string($sender) || !ctype_digit($sender) || $sender === $pageId ||
                    ($event['recipient']['id'] ?? null) !== $pageId) {
                    continue;
                }
                $timestamp = filter_var($event['timestamp'] ?? null, FILTER_VALIDATE_INT);
                $postback = $event['postback'] ?? null;
                if ($message === null && is_array($postback)) {
                    $choice = $this->choice($postback['payload'] ?? null);
                    if (!$choice || !$timestamp || $timestamp < 1) {
                        continue;
                    }
                    $title = is_string($postback['title'] ?? null) ? trim($postback['title']) : '';
                    $mid = is_string($postback['mid'] ?? null) ? $postback['mid'] : '';
                    yield [
                        'sender' => $sender, 'id' => 'postback:' . ($mid ?: $timestamp) . ':' . $choice,
                        'text' => mb_substr($title ?: 'Opción seleccionada', 0, 80), 'images' => [],
                        'timestamp' => min(now()->timestamp, intdiv($timestamp, 1000)), 'choice' => $choice,
                    ];
                    continue;
                }
                if (!is_array($message) || !empty($message['is_echo']) || !is_string($message['mid'] ?? null) || $message['mid'] === '') {
                    continue;
                }

                $text = is_string($message['text'] ?? null) ? mb_substr(trim($message['text']), 0, 8000) : '';
                $images = $this->images($message['attachments'] ?? null);
                $choice = $this->choice($message['quick_reply']['payload'] ?? null);
                if ($text !== '' || $images !== [] || $choice) {
                    yield [
                        'sender' => $sender, 'id' => $message['mid'], 'text' => $text === '' && !$images ? 'Opción seleccionada' : $text, 'images' => $images,
                        'timestamp' => $timestamp ? min(now()->timestamp, intdiv($timestamp, 1000)) : null,
                        'choice' => $images ? 'support:media:image' : $choice,
                    ];
                }
            }
        }
    }

    private function choice(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\Asupport:(?:menu:[1-4]|next:[a-f0-9]{16}|(?:branch|prod|price):[1-9]\d{0,17}|stock:[1-9]\d{0,17}:[1-9]\d{0,8}|greet:(?:branches|hours|products|complaints|more)|product:(?:pharmacist|branches|hours|promotions))\z/', $value)
            ? $value : null;
    }

    public function afterReceive(array $changes): void
    {
        foreach ($changes as $change) {
            $case = SupportCase::find($change['id']);
            if (!$case || $case->source !== 'messenger') {
                continue;
            }
            $id = $change['message_ids'][array_key_last($change['message_ids'])];
            if ($case->mode === 'bot') {
                $message = $case->messages()->find($id);
                $choice = $message?->payload['messenger_choice'] ?? null;
                try {
                    // Explicit selections and media use the same local, verified plans as WhatsApp.
                    if ($choice || !app(CloudflareWhatsAppDispatcher::class)->dispatch($case->id, $id, null, null)) {
                        app(WhatsAppSupportBot::class)->respond($case->id, $id, $choice);
                    }
                } catch (\Throwable $error) {
                    \Illuminate\Support\Facades\Log::warning('Messenger automation', ['type' => get_class($error)]);
                    SupportCase::whereKey($case->id)->where('mode', 'bot')->where('status', '!=', 'resolved')
                        ->whereDoesntHave('messages', fn ($query) => $query->where('author', 'customer')->where('id', '>', $id))
                        ->update(['mode' => 'manual', 'status' => 'pending', 'whatsapp_indicator' => 'human',
                            'whatsapp_handoff_reason' => 'Revisar la respuesta de Messenger.']);
                    app(SupportRealtime::class)->notify([['id' => $case->id, 'branch' => $case->agencia_id]]);
                }
            }
            if ($this->ai->settings()['messenger_profiles']) {
                $this->profile($case);
            }
        }
    }

    private function profile(SupportCase $case): void
    {
        $token = config('services.messenger_webhook.page_access_token');
        if (!$token || !SupportCase::whereKey($case->id)->where(fn ($q) => $q->whereNull('messenger_profile_checked_at')
            ->orWhere('messenger_profile_checked_at', '<', now()->subDay()))->toBase()->update(['messenger_profile_checked_at' => now()])) {
            return;
        }
        try {
            $result = \Illuminate\Support\Facades\Http::withToken($token)->withoutRedirecting()->timeout(3)
                ->get("https://graph.facebook.com/v27.0/{$case->messenger_recipient}", ['fields' => 'first_name,last_name,profile_pic']);
            if (!$result->successful() || (string) $result->json('id') !== $case->messenger_recipient) {
                return;
            }
            $name = trim($result->json('first_name') . ' ' . $result->json('last_name'));
            $picture = $this->images([['type' => 'image', 'payload' => ['url' => $result->json('profile_pic')]]])[0] ?? null;
            $updates = ['messenger_avatar' => $picture];
            if ($name !== '') {
                $updates['customer_name'] = mb_substr($name, 0, 160);
            }
            SupportCase::whereKey($case->id)->toBase()->update($updates);
            app(SupportRealtime::class)->notify([['id' => $case->id, 'branch' => $case->agencia_id]]);
        } catch (\Throwable) {
            // Optional profile data must never interrupt a conversation.
        }
    }

    private function images(mixed $attachments): array
    {
        if (!is_array($attachments)) {
            return [];
        }

        $images = [];
        $remainingBytes = 60000;
        foreach ($attachments as $attachment) {
            $url = $attachment['payload']['url'] ?? null;
            if (($attachment['type'] ?? null) !== 'image' || !is_string($url) || str_contains($url, '\\') || !filter_var($url, FILTER_VALIDATE_URL)) {
                continue;
            }

            $parts = parse_url($url);
            $host = strtolower($parts['host'] ?? '');
            if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass']) ||
                ($parts['port'] ?? 443) !== 443 ||
                !preg_match('/\A(?:[a-z0-9-]+\.)*(?:fbsbx\.com|fbcdn\.net)\z/', $host)) {
                continue;
            }

            // El payload se guarda en una columna TEXT.
            $bytes = strlen(json_encode($url, JSON_THROW_ON_ERROR)) + 1;
            if ($bytes > $remainingBytes) {
                continue;
            }

            $images[] = $url;
            $remainingBytes -= $bytes;
        }

        return $images;
    }
}
