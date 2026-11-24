<?php

namespace App\Http\Controllers;

use App\Models\SupportCase;
use App\Services\AIIntentService;
use App\Services\WhatsAppConversation;
use App\Services\WhatsAppAiExamples;
use App\Services\WhatsAppIntentDetector;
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
            'model' => ['required', Rule::in(AIIntentService::MODELS)],
            'limit' => ['required', 'integer', 'between:0,1000000'],
        ]);
        $ai->configure(['enabled' => (bool) $data['enabled'], 'model' => $data['model'], 'limit' => (int) $data['limit']]);

        return $this->show($request, $ai);
    }

    public function probe(Request $request, AIIntentService $ai)
    {
        $this->allowAdmin($request);
        return response()->json(['available' => $ai->probe()])->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, WhatsAppConversation $conversation)
    {
        $this->allowAdmin($request);
        $data = $request->validate(['question' => 'required|string|max:500']);
        $case = new SupportCase();
        $case->id = 0;
        $plan = $conversation->plan($case, $data['question'], null);

        return response()->json(['text' => $plan['reply'][0] ?? 'Está disponible el menú de atención.', 'indicator' => $plan['indicator'] ?? 'automatic'])
            ->header('Cache-Control', 'private, no-store');
    }

    private function allowAdmin(Request $request): void
    {
        abort_unless((int) $request->user()->id === 1, 403);
    }

    public function examples(Request $request, WhatsAppAiExamples $examples)
    {
        $this->allowAdmin($request);
        return response()->json($examples->latest())->header('Cache-Control', 'private, no-store');
    }

    public function suggest(Request $request, WhatsAppAiExamples $examples)
    {
        $user = $request->user();
        abort_unless((int) $user->id === 1 || $user->agencia_id, 403);
        $data = $request->validate(['example' => 'required|string|min:4|max:160', 'topic' => ['required', Rule::in(WhatsAppIntentDetector::OPERATIONAL)]]);
        $examples->suggest($data['example'], $data['topic']);
        return response()->noContent();
    }

    public function approve(Request $request, int $id, WhatsAppAiExamples $examples)
    {
        $this->allowAdmin($request);
        $data = $request->validate(['approved' => 'required|boolean']);
        abort_unless($examples->approve($id, (bool) $data['approved']), 404);
        return response()->noContent();
    }
}
