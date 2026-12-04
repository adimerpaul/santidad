<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class WhatsAppTestReplies
{
    public function phoneId(): string
    {
        return (string) config('services.whatsapp_webhook.test_phone_number_id');
    }

    public function isConfigured(): bool
    {
        return preg_match('/\A[0-9]{1,32}\z/', $this->phoneId())
            && preg_match('/\Av[0-9]+\.0\z/', (string) config('services.whatsapp_webhook.graph_version'))
            && trim((string) config('services.whatsapp_webhook.access_token')) !== '';
    }

    public function send(string $recipient, string $text, ?array $interactive = null, ?string $imageUrl = null): array
    {
        $validHttpsImage = is_string($imageUrl) && str_starts_with($imageUrl, 'https://') && filter_var($imageUrl, FILTER_VALIDATE_URL);

        if ($interactive !== null) {
            if ($validHttpsImage && ($interactive['type'] ?? '') === 'button' && empty($interactive['header'])) {
                $interactive['header'] = ['type' => 'image', 'image' => ['link' => $imageUrl]];
            }
            $message = ['type' => 'interactive', 'interactive' => $interactive];
        } elseif ($validHttpsImage && mb_strlen($text) <= 1024) {
            $message = ['type' => 'image', 'image' => ['link' => $imageUrl, 'caption' => $text]];
        } else {
            $message = ['type' => 'text', 'text' => ['body' => $text]];
        }

        return $this->postMessage($recipient, $message);
    }

    public function sendUploadedImage(string $recipient, string $caption, UploadedFile $image, string $mime): array
    {
        $stream = fopen($image->getPathname(), 'rb');
        if ($stream === false) {
            return ['failed', null, ['stage' => 'upload'], null];
        }
        $filename = $mime === 'image/png' ? 'imagen.png' : 'imagen.jpg';
        try {
            $upload = Http::withToken(config('services.whatsapp_webhook.access_token'))
                ->withoutRedirecting()->connectTimeout(3)->timeout(20)
                ->attach('file', $stream, $filename, ['Content-Type' => $mime])
                ->post($this->phoneEndpoint('media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
        } catch (ConnectionException) {
            return ['failed', null, ['stage' => 'upload'], null];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $id = $upload->json('id');
        if (!$upload->successful() || !is_string($id) || !preg_match('/\A[a-zA-Z0-9_-]{4,128}\z/', $id)) {
            return ['failed', null, ['stage' => 'upload', 'http_status' => $upload->status(),
                'code' => filter_var($upload->json('error.code'), FILTER_VALIDATE_INT) ?: null], null];
        }

        $media = ['id' => $id];
        if ($caption !== '') {
            $media['caption'] = $caption;
        }
        return [...$this->postMessage($recipient, ['type' => 'image', 'image' => $media]), $id];
    }

    private function phoneEndpoint(string $resource): string
    {
        return 'https://graph.facebook.com/' . config('services.whatsapp_webhook.graph_version') . '/' . $this->phoneId() . '/' . $resource;
    }

    private function postMessage(string $recipient, array $message): array
    {
        try {
            $response = Http::withToken(config('services.whatsapp_webhook.access_token'))
                ->withoutRedirecting()->connectTimeout(3)->timeout(8)->post($this->phoneEndpoint('messages'), [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $recipient,
                ] + $message);
        } catch (ConnectionException) {
            return ['unknown', null, null];
        }

        $id = $response->json('messages.0.id');
        if ($response->successful() && is_string($id) && $id !== '') {
            return ['accepted', $id, null];
        }

        $diagnostic = [
            'http_status' => $response->status(),
            'code' => filter_var($response->json('error.code'), FILTER_VALIDATE_INT) ?: null,
            'subcode' => filter_var($response->json('error.error_subcode'), FILTER_VALIDATE_INT) ?: null,
        ];

        return [$response->clientError() && $response->status() !== 408 ? 'failed' : 'unknown', null, $diagnostic];
    }

    public function fetchMedia(string $mediaId): ?array
    {
        if (!$this->isConfigured() || !preg_match('/\A[a-zA-Z0-9_-]{4,128}\z/', $mediaId)) {
            return null;
        }

        $version = config('services.whatsapp_webhook.graph_version');
        $token = (string) config('services.whatsapp_webhook.access_token');
        $metaUrl = 'https://graph.facebook.com/' . $version . '/' . $mediaId;

        try {
            $metaRes = Http::withToken($token)
                ->withoutRedirecting()
                ->connectTimeout(4)
                ->timeout(10)
                ->get($metaUrl);
        } catch (ConnectionException) {
            return null;
        }

        if (!$metaRes->successful()) {
            return null;
        }

        $downloadUrl = (string) $metaRes->json('url', '');
        $declaredMime = strtolower(trim(explode(';', (string) $metaRes->json('mime_type', ''))[0]));
        $fileSize = (int) $metaRes->json('file_size', 0);
        $maxBytes = 25 * 1024 * 1024;

        if ($fileSize > $maxBytes || !$this->isAllowedMetaMediaUrl($downloadUrl)) {
            return null;
        }

        try {
            $binRes = Http::withToken($token)
                ->withHeaders(['User-Agent' => 'curl/8.5.0'])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(25)
                ->get($downloadUrl);

            if (in_array($binRes->status(), [301, 302, 303, 307, 308], true)) {
                $redirectUrl = (string) $binRes->header('Location');
                if (!$this->isAllowedMetaMediaUrl($redirectUrl)) {
                    return null;
                }
                $binRes = Http::withHeaders(['User-Agent' => 'curl/8.5.0'])
                    ->withoutRedirecting()
                    ->connectTimeout(5)
                    ->timeout(25)
                    ->get($redirectUrl);
            }
        } catch (ConnectionException) {
            return null;
        }

        if (!$binRes->successful()) {
            return null;
        }

        $body = $binRes->body();
        if ($body === '' || strlen($body) > $maxBytes) {
            return null;
        }

        $headerMime = strtolower(trim(explode(';', (string) $binRes->header('Content-Type'))[0]));
        $mime = $declaredMime !== '' ? $declaredMime : ($headerMime !== '' ? $headerMime : 'application/octet-stream');

        return [
            'body' => $body,
            'mime_type' => $mime,
        ];
    }

    private function isAllowedMetaMediaUrl(string $url): bool
    {
        if (!str_starts_with($url, 'https://') || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = $parts['port'] ?? null;

        if ($scheme !== 'https' || ($port !== null && (int) $port !== 443)) {
            return false;
        }

        return (bool) preg_match('/\A(?:[a-z0-9-]+\.)*(?:fbsbx\.com|fbcdn\.net|whatsapp\.net|facebook\.com)\z/', $host);
    }
}
