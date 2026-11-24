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

    private function allowAdmin(Request $request): void
    {
        abort_unless((int) $request->user()->id === 1, 403);
    }
}
