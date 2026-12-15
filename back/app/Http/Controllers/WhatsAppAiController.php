<?php

namespace App\Http\Controllers;

use App\Services\AIIntentService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WhatsAppAiController extends Controller
{
    public function show(Request $request, AIIntentService $ai)
    {
        $this->allowAdmin($request);
        return response()->json($ai->summary())->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, AIIntentService $ai)
    {
        $this->allowAdmin($request);
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'messenger_enabled' => ['sometimes', 'boolean'],
            'messenger_profiles' => ['sometimes', 'boolean'],
            'model' => ['required', Rule::in(AIIntentService::MODELS)],
            'limit' => ['required', 'integer', 'between:0,1000000'],
            'fallback_model' => ['nullable', Rule::in(AIIntentService::MODELS)],
            'contingency' => ['sometimes', 'boolean'],
        ]);
        $ai->configure([
            'enabled' => (bool) $data['enabled'], 'model' => $data['model'], 'limit' => (int) $data['limit'],
            'fallback_model' => $data['fallback_model'] ?? '', 'contingency' => $data['contingency'] ?? false,
        ] + array_intersect_key($data, array_flip(['messenger_enabled', 'messenger_profiles'])));

        return $this->show($request, $ai);
    }

    public function probe(Request $request, AIIntentService $ai)
    {
        $this->allowAdmin($request);
        return response()->json(['available' => $ai->probe()])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, \App\Services\WhatsAppAiSimulator $simulator)
    {
        $this->allowAdmin($request);
        $data = $request->validate([
            'session_id' => 'required|uuid',
            'question' => 'required|string|max:2000',
            'use_ai' => 'required|boolean',
            'choice' => 'nullable|string|max:120',
        ]);

        return response()->json($simulator->turn((int) $request->user()->id, $data))
            ->header('Cache-Control', 'private, no-store');
    }

    public function resetPreview(Request $request, string $session)
    {
        $this->allowAdmin($request);
        app(\App\Services\WhatsAppAiSimulator::class)->reset((int) $request->user()->id, $session);
        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    public function recover(Request $request, string $id)
    {
        $this->allowAdmin($request);
        // An explicit operator action revokes an expired claim before invoking the local bot.
        $event = \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            $event = \Illuminate\Support\Facades\DB::table('whatsapp_ai_events')->where('id', $id)->lockForUpdate()->first();
            abort_unless($event, 404);
            abort_unless(in_array($event->state, ['pending', 'unknown', 'accepted', 'processing'], true)
                && $event->updated_at < now()->subMinutes(2) && (!$event->lease_until || $event->lease_until < now()), 409);
            \Illuminate\Support\Facades\DB::table('whatsapp_ai_events')->where('id', $id)->update([
                'state' => 'fallback', 'updated_at' => now(),
            ]);
            return $event;
        });
        $payload = $event->payload ? json_decode(\Illuminate\Support\Facades\Crypt::decryptString($event->payload), true) : [];
        app(\App\Services\WhatsAppSupportBot::class)->respond($event->case_id, $event->message_id,
            $payload['choice'] ?? null, $payload['location'] ?? null);
        return response()->json(['ok' => true]);
    }

    private function allowAdmin(Request $request): void
    {
        abort_unless((int) $request->user()->id === 1, 403);
    }
}
