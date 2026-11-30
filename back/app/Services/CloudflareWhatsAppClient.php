<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CloudflareWhatsAppClient
{
    public function request(string $path, array $data): ?\Illuminate\Http\Client\Response
    {
        $url = rtrim((string) config('services.whatsapp_ai.worker_url'), '/') . $path;
        if (!str_starts_with($url, 'https://') || strlen((string) config('services.whatsapp_ai.shared_secret')) < 64) {
            return null;
        }
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $timeout = max(1, min(4, (float) config('services.whatsapp_ai.dispatch_timeout', 3)));
        if ($path === '/preview') {
            $timeout = 35;
        } elseif ($path === '/probe') {
            $timeout = 12;
        }
        try {
            return Http::withHeaders(WhatsAppAiSignature::headers('POST', parse_url($url, PHP_URL_PATH), $body))
                ->withBody($body, 'application/json')->withoutRedirecting()->connectTimeout(min(5, $timeout))->timeout($timeout)->post($url);
        } catch (ConnectionException) {
            // An accepted event might already be running. Keep ownership external until a callback or operator action.
            return null;
        }
    }
}
