<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MessengerWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expected = config('services.messenger_webhook.verify_token');
        abort_unless(is_string($expected) && $expected !== '', 503);

        // PHP convierte los puntos en guiones bajos en los parámetros de consulta.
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
}
