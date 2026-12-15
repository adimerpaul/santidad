<?php

namespace App\Services;

use App\Models\SupportCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WhatsAppAiEvents
{
    public function __construct(
        private WhatsAppSupportBot $bot,
        private AIIntentService $ai,
        private WhatsAppAiContext $context,
        private WhatsAppAiToolkit $toolkit,
    ) {
    }

    public function claim(string $id, string $lease, bool $reserveCall = false): array
    {
        return DB::transaction(function () use ($id, $lease, $reserveCall) {
            $event = DB::table('whatsapp_ai_events')->where('id', $id)->first();
            abort_unless($event, 404);
            $case = SupportCase::lockForUpdate()->find($event->case_id);
            $event = DB::table('whatsapp_ai_events')->where('id', $id)->lockForUpdate()->first();
            if (in_array($event->state, ['completed', 'cancelled', 'failed', 'sending', 'fallback'], true)) {
                return ['skip' => true];
            }
            if (!$case || !$this->bot->canRespond($case) || !$this->bot->currentInbound($case, $event->message_id)) {
                DB::table('whatsapp_ai_events')->where('id', $id)->update(['state' => 'cancelled', 'updated_at' => now()]);
                return ['skip' => true];
            }
            $busy = DB::table('whatsapp_ai_events')->where('case_id', $case->id)->where('id', '!=', $id)
                ->whereIn('state', ['processing', 'sending'])->where('lease_until', '>', now())->exists();
            abort_if($busy || ($event->state === 'processing' && $event->lease_until > now()
                && !hash_equals((string) $event->lease_hash, hash('sha256', $lease))), 409);
            $message = $this->bot->currentInbound($case, $event->message_id);
            $payload = json_decode(Crypt::decryptString($event->payload), true);
            if ($case->mode === 'manual'
                && !app(WhatsAppOrderIntake::class)->canAnswerPostOrderMessage($case, $message->text, $payload['choice'] ?? null, $payload['location'] ?? null)) {
                DB::table('whatsapp_ai_events')->where('id', $id)->update(['state' => 'cancelled', 'updated_at' => now()]);
                return ['skip' => true];
            }
            DB::table('whatsapp_ai_events')->where('id', $id)->update([
                'state' => 'processing', 'lease_hash' => hash('sha256', $lease), 'lease_until' => now()->addSeconds(90),
                'context_hash' => WhatsAppSupportBot::fingerprint($case), 'updated_at' => now(),
            ]);
            $choice = $payload['choice'] ?? null;
            $aiInformationalChoices = [
                'support:greet:branches',
                'support:greet:hours',
                'support:product:branches',
                'support:product:hours',
                'support:product:promotions',
            ];
            $skipAiForChoice = $choice !== null && $choice !== ''
                && !in_array($choice, $aiInformationalChoices, true)
                && !str_starts_with((string) $choice, 'support:branch:');
            $context = $this->context->project($case, $message->text);
            $context['local'] = $context['local'] || !$this->ai->enabled($case->source)
                || $skipAiForChoice || $payload['location'] !== null;

            $initialCall = null;
            $budgetDenied = false;
            if ($reserveCall && !$context['local']) {
                $candidate = (string) Str::uuid();
                if ($this->ai->reserve($candidate, $id)) {
                    $initialCall = $candidate;
                } else {
                    $budgetDenied = true;
                }
            }

            return $context + [
                'settings' => $this->ai->settings(),
                'initial_call' => $initialCall,
                'budget_denied' => $budgetDenied,
            ];
        }, 3);
    }

    public function owned(string $id, string $lease): object
    {
        $event = DB::table('whatsapp_ai_events')->where('id', $id)->first();
        abort_unless($event, 404);
        abort_unless($event->state === 'processing' && $event->lease_until > now()
            && hash_equals((string) $event->lease_hash, hash('sha256', $lease)), 409);
        return $event;
    }

    public function tools(
        string $id,
        string $lease,
        array $topics = [],
        array $toolCalls = [],
        ?array $reportUsage = null,
        bool $reserveDraft = false,
    ): array {
        $event = $this->owned($id, $lease);
        if ($reportUsage && !empty($reportUsage['call_id'])) {
            $this->ai->usage((string) $reportUsage['call_id'], (array) ($reportUsage['usage'] ?? []));
        }
        $case = SupportCase::find($event->case_id);
        abort_unless($case && $this->bot->canRespond($case) && $this->bot->currentInbound($case, $event->message_id), 409);
        $payload = json_decode(Crypt::decryptString($event->payload), true);
        $message = $this->bot->currentInbound($case, $event->message_id);
        $execution = $this->toolkit->run($case, $message->text, $payload['choice'], $payload['location'], $toolCalls, $topics);

        $snapshot = [
            'topics' => $execution['resolved_topics'],
            'tool_calls' => $toolCalls,
        ];
        DB::table('whatsapp_ai_events')->where('id', $id)->where('state', 'processing')->update([
            'plan' => Crypt::encryptString(json_encode($snapshot)), 'updated_at' => now(),
        ]);

        $draftCall = null;
        $budgetDenied = false;
        if ($reserveDraft && $execution['can_write'] && $this->ai->enabled($case->source)) {
            $candidate = (string) Str::uuid();
            if ($this->ai->reserve($candidate, $id)) {
                $draftCall = $candidate;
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

    public function finish(
        string $id,
        string $lease,
        bool $fallback,
        string $tone,
        ?string $draft = null,
        ?array $reportUsage = null,
        bool $directReply = false,
    ): array {
        $event = $this->owned($id, $lease);
        if ($reportUsage && !empty($reportUsage['call_id'])) {
            $this->ai->usage((string) $reportUsage['call_id'], (array) ($reportUsage['usage'] ?? []));
        }
        $case = SupportCase::find($event->case_id);
        if (!$case || WhatsAppSupportBot::fingerprint($case) !== $event->context_hash || !$this->bot->canRespond($case)
            || !$this->bot->currentInbound($case, $event->message_id)) {
            DB::table('whatsapp_ai_events')->where('id', $id)->update(['state' => 'cancelled', 'updated_at' => now()]);
            return ['state' => 'cancelled'];
        }
        if (!$this->ai->enabled($case->source)) {
            $fallback = true;
        }
        $snapshot = $event->plan ? json_decode(Crypt::decryptString($event->plan), true) : null;
        abort_unless($fallback || $snapshot || $directReply, 422);
        $updated = DB::table('whatsapp_ai_events')->where('id', $id)->where('state', 'processing')
            ->where('lease_hash', hash('sha256', $lease))->update(['state' => 'sending', 'updated_at' => now()]);
        if (!$updated) {
            return ['state' => 'sending'];
        }
        $payload = json_decode(Crypt::decryptString($event->payload), true);
        // Rendering is repeated against current prices, stock and policy just before sending.
        $this->bot->respond(
            $event->case_id,
            $event->message_id,
            $payload['choice'],
            $payload['location'],
            $fallback ? null : ($snapshot['topics'] ?? []),
            !$fallback,
            $tone,
            $fallback ? null : $draft,
            $fallback ? [] : ($snapshot['tool_calls'] ?? []),
            !$fallback && $directReply && !$snapshot,
        );
        $nextInbound = $case->messages()->where('author', 'customer')->where('id', '>', $event->message_id)->min('id');
        $reply = $case->messages()->where('author', 'bot')->where('id', '>', $event->message_id)
            ->when($nextInbound, fn ($query) => $query->where('id', '<', $nextInbound))->latest('id')->first();
        $delivery = $case->source === 'messenger' ? ($reply?->payload['messenger_state'] ?? 'unknown') : $reply?->whatsapp_state;
        $state = !$reply ? 'cancelled' : ($delivery === 'accepted' ? 'completed' : 'failed');
        DB::table('whatsapp_ai_events')->where('id', $id)->update([
            'state' => $state, 'error' => $reply && $state === 'failed' ? $case->source . '_' . $delivery : null,
            'payload' => null, 'plan' => null, 'updated_at' => now(),
        ]);
        if ($reply) {
            $this->ai->record($fallback ? 'fallback' : 'success');
            $topics = $snapshot['topics'] ?? [];
            if ($topics) {
                $this->ai->record('tools', count($topics));
            }
            if (array_intersect($topics, ['producto', 'precio', 'disponibilidad', 'promociones'])) {
                $this->ai->record('products');
            }
            if (array_intersect($topics, ['horario', 'abierta'])) {
                $this->ai->record('hours');
            }
            if ($case->fresh()?->mode === 'manual') {
                $this->ai->record('human');
            }
        }
        return ['state' => $state];
    }
}
