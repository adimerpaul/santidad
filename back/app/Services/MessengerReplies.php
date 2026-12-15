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

    public function send(SupportMessage $reply, string $recipient, ?UploadedFile $image): array
    {
        $page = config('services.messenger_webhook.page_id');
        $url = "https://graph.facebook.com/v27.0/{$page}/messages";
        $client = Http::withToken(config('services.messenger_webhook.page_access_token'))
            ->withoutRedirecting()->connectTimeout(5)->timeout(20);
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
            } else {
                $body['message'] = ['text' => $reply->text];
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
