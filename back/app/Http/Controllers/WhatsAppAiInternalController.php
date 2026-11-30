<?php

namespace App\Http\Controllers;

use App\Services\AIIntentService;
use App\Services\WhatsAppAiEvents;
use App\Services\WhatsAppAiSimulator;
use App\Services\WhatsAppAiToolkit;
use App\Services\WhatsAppIntentDetector;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WhatsAppAiInternalController extends Controller
{
    public function execute(Request $request, WhatsAppAiEvents $events, AIIntentService $ai, WhatsAppAiSimulator $simulator)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['authorize', 'claim', 'tools', 'finish', 'fallback', 'reserve', 'usage', 'simulation_tools'])],
            'simulation_id' => 'required_if:action,simulation_tools|uuid',
            'publication_nonce' => 'sometimes|uuid',
            'event_id' => 'nullable|uuid',
            'lease' => 'required|uuid',
            'reserve_call' => 'sometimes|boolean',
            'reserve_draft' => 'sometimes|boolean',
            'direct_reply' => 'sometimes|boolean',
            'topics' => 'sometimes|array|max:5',
            'topics.*' => ['string', Rule::in(WhatsAppIntentDetector::OPERATIONAL)],
            'tool_calls' => 'sometimes|array|max:4',
            'tool_calls.*.name' => ['required_with:tool_calls', 'string', Rule::in(WhatsAppAiToolkit::ALLOWED_TOOLS)],
            'tool_calls.*.arguments' => 'sometimes|array|max:8',
            'tone' => ['sometimes', Rule::in(['directo', 'cordial'])],
            'draft' => 'nullable|string|max:1400',
            'call_id' => 'sometimes|uuid',
            'usage' => 'sometimes|array',
            'usage.prompt_tokens' => 'sometimes|numeric|min:0|max:100000',
            'usage.completion_tokens' => 'sometimes|numeric|min:0|max:100000',
            'usage.neurons' => 'sometimes|numeric|min:0|max:1000000',
            'usage.latency_ms' => 'sometimes|numeric|min:0|max:120000',
            'usage.errors' => 'sometimes|integer|between:0,1',
            'usage.invalid' => 'sometimes|integer|between:0,1',
            'report_usage' => 'sometimes|array',
            'report_usage.call_id' => 'required_with:report_usage|uuid',
            'report_usage.usage' => 'sometimes|array',
            'report_usage.usage.prompt_tokens' => 'sometimes|numeric|min:0|max:100000',
            'report_usage.usage.completion_tokens' => 'sometimes|numeric|min:0|max:100000',
            'report_usage.usage.neurons' => 'sometimes|numeric|min:0|max:1000000',
            'report_usage.usage.latency_ms' => 'sometimes|numeric|min:0|max:120000',
            'report_usage.usage.errors' => 'sometimes|integer|between:0,1',
            'report_usage.usage.invalid' => 'sometimes|integer|between:0,1',
        ]);

        $action = $data['action'];
        if ($action === 'simulation_tools') {
            return response()->json($simulator->facts(
                $data['simulation_id'],
                $data['topics'] ?? [],
                $data['tool_calls'] ?? [],
                $data['report_usage'] ?? null,
                (bool) ($data['reserve_draft'] ?? false),
            ));
        }
        if ($action === 'authorize') {
            abort_unless(!empty($data['publication_nonce']), 422);
            if (!empty($data['event_id'])) {
                abort_unless(DB::table('whatsapp_ai_events')->where('id', $data['event_id'])->exists(), 404);
            }
            abort_unless(DB::table('whatsapp_ai_nonces')->insertOrIgnore([
                'id' => $data['publication_nonce'], 'expires_at' => now()->addMinutes(5),
            ]), 409);
            return response()->json(['ok' => true]);
        }
        if ($action === 'claim') {
            abort_unless(!empty($data['event_id']), 422);
            return response()->json($events->claim($data['event_id'], $data['lease'], (bool) ($data['reserve_call'] ?? false)));
        }
        if (!empty($data['event_id'])) {
            $events->owned($data['event_id'], $data['lease']);
        } else {
            abort_unless(in_array($action, ['reserve', 'usage'], true), 422);
        }
        if ($action === 'reserve') {
            abort_unless(!empty($data['call_id']), 422);
            return response()->json(['allowed' => $ai->reserve($data['call_id'], $data['event_id'] ?? null)]);
        }
        if ($action === 'usage') {
            abort_unless(!empty($data['call_id']), 422);
            $ai->usage($data['call_id'], $data['usage'] ?? []);
            return response()->json(['ok' => true]);
        }
        if ($action === 'tools') {
            return response()->json($events->tools(
                $data['event_id'],
                $data['lease'],
                $data['topics'] ?? [],
                $data['tool_calls'] ?? [],
                $data['report_usage'] ?? null,
                (bool) ($data['reserve_draft'] ?? false),
            ));
        }
        return response()->json($events->finish(
            $data['event_id'],
            $data['lease'],
            $action === 'fallback',
            $data['tone'] ?? 'directo',
            $data['draft'] ?? null,
            $data['report_usage'] ?? null,
            (bool) ($data['direct_reply'] ?? false),
        ));
    }
}
