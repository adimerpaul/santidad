<?php

namespace App\Http\Middleware;

use App\Services\WhatsAppAiSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AuthenticateWhatsAppAi
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->isSecure() || app()->environment('local', 'testing'), 403);
        abort_unless(strlen((string) config('services.whatsapp_ai.shared_secret')) >= 64, 503);
        $timestamp = (string) $request->header('X-Santidad-Time');
        $nonce = (string) $request->header('X-Santidad-Nonce');
        abort_unless(ctype_digit($timestamp) && abs(now()->timestamp - (int) $timestamp) <= 120 && Str::isUuid($nonce), 401);
        abort_if(strlen($request->getContent()) > 16384, 413);
        $expected = WhatsAppAiSignature::sign($request->method(), $request->getPathInfo(), $request->getContent(), $timestamp, $nonce);
        abort_unless(hash_equals($expected, (string) $request->header('X-Santidad-Signature')), 401);
        if (random_int(1, 50) === 1) {
            DB::table('whatsapp_ai_nonces')->where('expires_at', '<', now())->delete();
        }
        abort_unless(DB::table('whatsapp_ai_nonces')->insertOrIgnore(['id' => $nonce, 'expires_at' => now()->addMinutes(5)]), 409);

        return $next($request);
    }
}
