<?php

namespace App\Http\Controllers;

use App\Services\MessengerInbox;
use App\Http\Middleware\PublishSupportChanges;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use JsonException;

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

    public function receive(Request $request, MessengerInbox $inbox): Response
    {
        $secret = (string) config('services.messenger_webhook.app_secret');
        $pageId = (string) config('services.messenger_webhook.page_id');
        abort_if($secret === '' || !ctype_digit($pageId), 503);

        $body = $request->getContent();
        $expected = 'sha256=' . hash_hmac('sha256', $body, $secret);
        abort_unless(hash_equals($expected, (string) $request->header('X-Hub-Signature-256')), 403);

        try {
            $payload = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400);
        }
        abort_unless(is_array($payload) && ($payload['object'] ?? null) === 'page' && is_array($payload['entry'] ?? null), 400);

        $request->attributes->set(PublishSupportChanges::ATTRIBUTE, $inbox->receive($payload['entry'], $pageId));

        return response('EVENT_RECEIVED');
    }
}
