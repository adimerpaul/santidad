<?php

namespace App\Services;

use App\Models\SupportCase;
use Generator;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class MessengerInbox
{
    public function receive(array $entries, string $pageId): array
    {
        return DB::transaction(function () use ($entries, $pageId) {
            $changes = [];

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
                    'mode' => 'manual',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]], ['messenger_thread_key'], ['messenger_thread_key']);

                $case = SupportCase::where('messenger_thread_key', $threadKey)->lockForUpdate()->firstOrFail();
                if ($case->messages()->where('messenger_event_key', $eventKey)->exists()) {
                    continue;
                }

                if ($case->status === 'resolved') {
                    $case->status = $case->agencia_id ? 'open' : 'pending';
                }
                $case->touch();

                $message = $case->messages()->make([
                    'author' => 'customer',
                    'text' => $incoming['text'] !== '' ? $incoming['text'] : 'Imagen adjunta',
                    'payload' => array_filter([
                        'messenger_images' => $incoming['images'],
                        'messenger_timestamp' => $incoming['timestamp'],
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
                    ($event['recipient']['id'] ?? null) !== $pageId || !is_array($message) ||
                    !empty($message['is_echo']) || !is_string($message['mid'] ?? null) || $message['mid'] === '') {
                    continue;
                }

                $text = is_string($message['text'] ?? null) ? mb_substr(trim($message['text']), 0, 8000) : '';
                $images = $this->images($message['attachments'] ?? null);
                if ($text !== '' || $images !== []) {
                    $timestamp = filter_var($event['timestamp'] ?? null, FILTER_VALIDATE_INT);
                    yield [
                        'sender' => $sender, 'id' => $message['mid'], 'text' => $text, 'images' => $images,
                        'timestamp' => $timestamp ? min(now()->timestamp, intdiv($timestamp, 1000)) : null,
                    ];
                }
            }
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
