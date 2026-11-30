<?php

namespace App\Services;

use App\Models\SupportCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppAiSimulator
{
    public function __construct(
        private WhatsAppConversation $conversation,
        private WhatsAppReplyComposer $composer,
        private WhatsAppAiContext $context,
        private WhatsAppAiToolkit $toolkit,
        private AIIntentService $ai,
        private CloudflareWhatsAppClient $client,
    ) {
    }

    public function turn(int $admin, array $data): array
    {
        $key = $this->key($admin, $data['session_id']);
        $lock = Cache::lock("$key:lock", 55);
        abort_unless($lock->get(), 409);
        try {
            $started = hrtime(true);
            $state = Cache::get($key, []);
            $case = $this->sandboxCase($state);
            $question = $data['question'];
            $choice = $data['choice'] ?? null;
            if ($choice === null && app(WhatsAppOrderIntake::class)->detect($question) !== null) {
                $state['manual'] = false;
            }
            $history = is_array($state['history'] ?? null) ? $state['history'] : [];
            $context = $this->context->project($case, $question, $history);
            $proposal = [];
            $settings = $this->ai->settings();

            $aiInformationalChoices = [
                'support:greet:branches',
                'support:greet:hours',
                'support:product:branches',
                'support:product:hours',
                'support:product:promotions',
            ];
            $skipAiForChoice = $choice !== null && $choice !== ''
                && !in_array($choice, $aiInformationalChoices, true)
                && !str_starts_with($choice, 'support:branch:');
            $reason = match (true) {
                !$data['use_ai'] => 'selected_local',
                $skipAiForChoice => 'interactive_choice',
                !empty($settings['contingency']) => 'contingency_active',
                Cache::has('whatsapp-cloudflare-circuit') => 'circuit_open',
                $context['local'] => $context['local_reason'] ?? 'local_policy',
                default => null,
            };

            if ($reason === null && empty($state['manual'])) {
                $reason = 'worker_unavailable';
                if ($this->ai->configured()) {
                    $initialCall = (string) Str::uuid();
                    if (!$this->ai->reserve($initialCall, null)) {
                        $reason = 'budget_exhausted';
                    } else {
                        $turn = (string) Str::uuid();
                        Cache::put("whatsapp-ai-simulation-turn:$turn", [
                            'state' => $state,
                            'question' => $question,
                            'choice' => $choice,
                            'initial_call' => $initialCall,
                        ], 60);
                        try {
                            $response = $this->client->request('/preview', $context + [
                                'simulation_id' => $turn,
                                'initial_call' => $initialCall,
                                'settings' => $settings,
                            ]);
                            if ($response?->successful()) {
                                $proposal = $response->json('result') ?? [];
                                $this->reconcileSimulatorUsage($initialCall, $proposal);
                                $reportedReason = $proposal['reason'] ?? null;
                                $reason = match (true) {
                                    ($proposal['used_ai'] ?? false) === true => null,
                                    !in_array($proposal['protocol'] ?? null, [2, 3], true) => 'worker_outdated',
                                    in_array($reportedReason, ['budget_exhausted', 'simulation_tools_failed', 'simulation_callback_failed'], true) => $reportedReason,
                                    default => 'inference_fallback',
                                };
                            } else {
                                $this->refundUnreportedCall($initialCall);
                            }
                        } catch (\Throwable $e) {
                            $this->refundUnreportedCall($initialCall);
                            throw $e;
                        } finally {
                            Cache::forget("whatsapp-ai-simulation-turn:$turn");
                        }
                    }
                }
            }

            $toolCalls = is_array($proposal['tool_calls'] ?? null) ? $proposal['tool_calls'] : [];
            $topics = array_values(array_intersect($proposal['topics'] ?? [], WhatsAppIntentDetector::OPERATIONAL));
            $directReply = (bool) ($proposal['direct_reply'] ?? false);
            $usedAi = $reason === null;
            $replies = [];
            $verifiedFacts = [];
            $written = false;
            $draftReason = null;

            if (empty($state['manual'])) {
                $draft = $proposal['draft'] ?? null;
                $evalReason = null;
                if ($usedAi && $directReply && !$toolCalls && !$topics) {
                    $plan = $this->conversation->plan($case, $question, $choice, null, null);
                    $grounding = $this->toolkit->courtesyGrounding($context['message'] ?? $question);
                    $verifiedFacts = WhatsAppAiDraft::facts($plan);
                    $evalReason = WhatsAppAiDraft::evaluate($plan, is_string($draft) ? $draft : null, $grounding)['reason'];
                    $plan = WhatsAppAiDraft::apply($plan, is_string($draft) ? $draft : null, true, $grounding);
                } elseif ($usedAi) {
                    $execution = $this->toolkit->run($case, $question, $choice, null, $toolCalls, $topics);
                    $topics = $execution['resolved_topics'] ?: $topics;
                    $verifiedFacts = $execution['verified_facts'] ?: ($execution['facts_summary'] ?? []);
                    $evalReason = WhatsAppAiDraft::evaluate(
                        $execution['plan'],
                        is_string($draft) ? $draft : null,
                        $execution['grounding'],
                    )['reason'];
                    $plan = WhatsAppAiDraft::apply(
                        $execution['plan'],
                        is_string($draft) ? $draft : null,
                        true,
                        $execution['grounding'],
                    );
                } else {
                    $plan = $this->conversation->plan($case, $question, $choice, null, null);
                    $verifiedFacts = WhatsAppAiDraft::facts($plan);
                    $plan = WhatsAppAiDraft::apply($plan, null, false);
                }

                $written = (bool) ($plan['ai_written'] ?? false);
                if ($usedAi && !$written) {
                    $draftReason = is_string($draft) && trim($draft) !== ''
                        ? ($evalReason ?? 'invalid_draft')
                        : ($proposal['draft_reason'] ?? ($evalReason ?? 'draft_unavailable'));
                }

                $tone = $usedAi && ($proposal['tone'] ?? '') === 'cordial' ? 'cordial' : 'directo';
                [$step, $replies] = $this->composer->compose($case, $question, null, $plan, $tone);
                $updatedHistory = array_slice(array_merge($history, [
                    ['role' => 'user', 'content' => $this->context->sanitize($question)],
                    ['role' => 'assistant', 'content' => mb_substr((string) ($replies[0][0] ?? ''), 0, 350)],
                ]), -6);

                Cache::put($key, [
                    'step' => $step,
                    'context' => $this->composer->context($plan, $step),
                    'manual' => $step === null,
                    'history' => $updatedHistory,
                ], now()->addMinutes(30));
            }

            $productImage = $plan['product_image_name'] ?? ($plan['product_image'] ?? null);
            return [
                'replies' => array_map(fn ($reply, $idx) => [
                    'text' => $reply[0],
                    'interactive' => $reply[1] ?? null,
                    'image' => $idx === 0 ? $productImage : null,
                ], $replies, array_keys($replies)),
                'engine' => $usedAi ? 'ai' : 'traditional',
                'ai_written' => $written,
                'verified_facts' => $verifiedFacts,
                'draft_reason' => $draftReason,
                'reason' => $usedAi ? null : $reason,
                'callback_status' => filter_var($proposal['status'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 400, 'max_range' => 599],
                ]) ?: null,
                'intents' => $context['intents'],
                'resolved_intents' => $topics,
                'tools' => $proposal['tools'] ?? [],
                'usage' => $proposal['usage'] ?? [],
                'latency_ms' => (int) ((hrtime(true) - $started) / 1000000),
                'handoff' => empty($replies) || ($step ?? null) === null,
            ];
        } finally {
            $lock->release();
        }
    }

    public function facts(
        string $turn,
        array $topics = [],
        array $toolCalls = [],
        ?array $reportUsage = null,
        bool $reserveDraft = false,
    ): array {
        $input = Cache::get("whatsapp-ai-simulation-turn:$turn");
        abort_unless($input, 404);
        if ($reportUsage && !empty($reportUsage['call_id'])) {
            $this->ai->usage((string) $reportUsage['call_id'], (array) ($reportUsage['usage'] ?? []));
        }
        $case = $this->sandboxCase($input['state']);
        $execution = $this->toolkit->run($case, $input['question'], $input['choice'] ?? null, null, $toolCalls, $topics);

        $draftCall = null;
        $budgetDenied = false;
        if ($reserveDraft && $execution['can_write']) {
            $candidate = (string) Str::uuid();
            if ($this->ai->reserve($candidate, null)) {
                $draftCall = $candidate;
                $input['draft_call'] = $candidate;
                Cache::put("whatsapp-ai-simulation-turn:$turn", $input, 60);
            } else {
                $budgetDenied = true;
            }
        }

        return [
            'facts' => $execution['facts'],
            'verified_facts' => $execution['verified_facts'],
            'phrases' => $execution['phrases'],
            'tool_results' => $execution['tool_results'],
            'grounding' => $execution['grounding'],
            'handoff' => $execution['handoff'],
            'can_write' => $execution['can_write'],
            'indicator' => $execution['indicator'],
            'resolved_topics' => $execution['resolved_topics'],
            'draft_call' => $draftCall,
            'budget_denied' => $budgetDenied,
        ];
    }

    public function reset(int $admin, string $session): void
    {
        $key = $this->key($admin, $session);
        $lock = Cache::lock("$key:lock", 55);
        abort_unless($lock->get(), 409);
        try {
            Cache::forget($key);
        } finally {
            $lock->release();
        }
    }

    private function reconcileSimulatorUsage(string $initialCall, array $proposal): void
    {
        if (!empty($proposal['unreported_usage']) && is_array($proposal['unreported_usage'])) {
            foreach ($proposal['unreported_usage'] as $entry) {
                if (!empty($entry['call_id']) && is_array($entry['usage'] ?? null)) {
                    $exists = DB::table('whatsapp_ai_calls')->where('id', $entry['call_id'])->exists();
                    if ($exists) {
                        $this->ai->usage((string) $entry['call_id'], $entry['usage']);
                    }
                }
            }
        }

        $firstCall = DB::table('whatsapp_ai_calls')->where('id', $initialCall)->first();
        if ($firstCall && !$firstCall->reported) {
            if (!empty($proposal['usage'][0]) && is_array($proposal['usage'][0])) {
                $this->ai->usage($initialCall, $proposal['usage'][0]);
            } else {
                $this->refundUnreportedCall($initialCall);
            }
        }
    }

    private function refundUnreportedCall(string $callId): void
    {
        DB::transaction(function () use ($callId) {
            $call = DB::table('whatsapp_ai_calls')->where('id', $callId)->lockForUpdate()->first();
            if ($call && !$call->reported) {
                DB::table('whatsapp_ai_limits')
                    ->where('bucket', "cf:{$call->day}:budget")
                    ->update(['used' => DB::raw('CASE WHEN used >= ' . (int) $call->reserved . ' THEN used - ' . (int) $call->reserved . ' ELSE 0 END')]);
                DB::table('whatsapp_ai_calls')->where('id', $callId)->delete();
            }
        });
    }

    private function key(int $admin, string $session): string
    {
        return "whatsapp-ai-simulation:$admin:$session";
    }

    private function sandboxCase(array $state): SupportCase
    {
        $case = new SupportCase(['mode' => 'bot']);
        $case->whatsapp_context = $state['context'] ?? [];
        $case->whatsapp_context_expires_at = now()->addMinutes(30);
        $case->whatsapp_bot_step = $state['step'] ?? null;
        return $case;
    }
}
