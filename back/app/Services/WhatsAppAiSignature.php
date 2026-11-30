<?php

namespace App\Services;

use Illuminate\Support\Str;

class WhatsAppAiSignature
{
    public static function headers(string $method, string $path, string $body): array
    {
        $timestamp = (string) now()->timestamp;
        $nonce = (string) Str::uuid();

        return [
            'X-Santidad-Time' => $timestamp,
            'X-Santidad-Nonce' => $nonce,
            'X-Santidad-Signature' => self::sign($method, $path, $body, $timestamp, $nonce),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    public static function sign(string $method, string $path, string $body, string $timestamp, string $nonce): string
    {
        return hash_hmac('sha256', strtoupper($method) . "\n$path\n$timestamp\n$nonce\n" . hash('sha256', $body),
            (string) config('services.whatsapp_ai.shared_secret'));
    }
}
