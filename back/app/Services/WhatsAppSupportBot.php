<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\SupportCase;
use App\Models\SupportMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class WhatsAppSupportBot
{
    public function __construct(
        private WhatsAppTestReplies $whatsapp,
        private SupportRealtime $realtime,
        private WhatsAppConversation $conversation,
        private WhatsAppProductCatalog $catalog,
        private WhatsAppReplyComposer $composer,
        private WhatsAppAiToolkit $toolkit,
        private MessengerReplies $messenger,
    ) {
    }

    public function enabled(): bool
    {
        return config('services.whatsapp_webhook.bot_enabled', false) && $this->whatsapp->isConfigured();
    }

    public function respond(
        int $caseId,
        int $inboundId,
        ?string $choice = null,
        ?array $location = null,
        ?array $topics = null,
        bool $ai = false,
        string $tone = 'directo',
        ?string $draft = null,
        array $toolCalls = [],
        bool $directReply = false,
    ): void {
        $lock = Cache::lock("whatsapp-reply:$caseId", 90);
        if (!$lock->get()) {
            return;
        }
        try {
            $original = SupportCase::find($caseId);
            $inbound = $original && $this->canRespond($original) ? $this->currentInbound($original, $inboundId) : null;
            if (!$inbound) {
                return;
            }
            if ($original->mode === 'manual'
                && !app(WhatsAppOrderIntake::class)->canAnswerPostOrderMessage($original, $inbound->text, $choice, $location)) {
                return;
            }
            if ($ai && $directReply) {
                $plan = $this->conversation->plan($original, $inbound->text, $choice, $location, $topics);
                $grounding = $this->toolkit->courtesyGrounding($inbound->text);
                $plan = WhatsAppAiDraft::apply($plan, $draft, true, $grounding);
            } elseif ($ai) {
                $execution = $this->toolkit->run($original, $inbound->text, $choice, $location, $toolCalls, $topics ?? []);
                $plan = WhatsAppAiDraft::apply($execution['plan'], $draft, true, $execution['grounding']);
            } else {
                $plan = $this->conversation->plan($original, $inbound->text, $choice, $location, $topics);
                $plan = WhatsAppAiDraft::apply($plan, $draft, false);
            }
            $reservation = DB::transaction(function () use ($caseId, $inboundId, $original, $inbound, $choice, $plan, $tone, $ai) {
                $case = SupportCase::lockForUpdate()->find($caseId);
                if (!$case || !$this->canRespond($case) || !$this->currentInbound($case, $inboundId)
                    || self::fingerprint($case) !== self::fingerprint($original)) {
                    return null;
                }
                foreach ($plan['products'] ?? [] as $productId) {
                    if (!$this->catalog->find($productId)) {
                        return null;
                    }
                }
                [$step, $replies] = $this->composer->compose($case, $inbound->text, $choice, $plan, $tone);
                if ($case->mode === 'manual') {
                    if ($step === null || ($plan['indicator'] ?? null) === 'human' || !empty($plan['context']['unknown'])) {
                        return null;
                    }
                }
                // Reservar antes de la red impide reenvíos tras un timeout o caída del proceso.
                $hasPayloadCol = SupportMessage::hasPayloadColumn();
                $storedImage = $plan['product_image_name'] ?? ($plan['product_image'] ?? null);
                $isMessenger = $case->source === 'messenger';
                if ($isMessenger) {
                    $replies = $this->messenger->format($replies, $plan ?? [], $step === null, $choice);
                }
                $messages = [];
                foreach ($replies as $idx => $reply) {
                    $interactive = $reply[1] ?? null;
                    $msgImage = $idx === 0 ? $storedImage : null;
                    $attrs = ['author' => 'bot', 'text' => $reply[0], 'whatsapp_state' => 'unknown'];
                    if ($hasPayloadCol && ($msgImage !== null || $interactive !== null)) {
                        $attrs['payload'] = array_filter([
                            'image' => $msgImage,
                            'interactive' => $interactive,
                        ], fn ($v) => $v !== null);
                    }
                    if ($isMessenger) {
                        unset($attrs['whatsapp_state']);
                        $attrs['payload'] = array_filter(['messenger_state' => 'sending', 'image' => $reply[2] ?? null,
                            'interactive' => $interactive]);
                    }
                    $message = $case->messages()->create($attrs);
                    $messages[] = [$message->id, $reply[0], $interactive];
                }

                return compact('case', 'plan', 'step', 'messages', 'ai');
            });
            if (!$reservation) {
                return;
            }
            $case = $reservation['case'];
            $state = 'unknown';
            $imageUrl = $reservation['plan']['product_image'] ?? null;
            foreach ($reservation['messages'] as $index => [$id, $text, $interactive]) {
                $fresh = SupportCase::find($caseId);
                if (!$fresh || !$this->canRespond($fresh) || self::fingerprint($fresh) !== self::fingerprint($original)
                    || (int) $fresh->messages()->where('author', 'customer')->max('id') !== $inboundId) {
                    break;
                }
                if ($case->source === 'messenger') {
                    $out = SupportMessage::findOrFail($id);
                    $result = $this->messenger->send($out, $case->messenger_recipient, null);
                    $state = $result['messenger_state'];
                    $out->payload = $result + $out->payload;
                    $out->save();
                    if ($state !== 'accepted' && empty($out->payload['image'])) {
                        break;
                    }
                    continue;
                }
                $sendImage = $index === 0 ? $imageUrl : null;
                if ($sendImage && str_starts_with($sendImage, 'https://') && ($interactive['type'] ?? null) === 'list') {
                    // WhatsApp list messages do not support image headers; send product photo first when verified HTTPS URL exists.
                    $this->whatsapp->send($case->whatsapp_recipient, '', null, $sendImage);
                    $sendImage = null;
                }
                [$state, $messageId] = $this->whatsapp->send($case->whatsapp_recipient, $text, $interactive, $sendImage);
                if ($state === 'failed' && ($interactive['type'] ?? '') === 'carousel') {
                    // Solo ante rechazo explícito. Un timeout podría corresponder a un envío aceptado.
                    $fallback = $reservation['plan']['reply'][2];
                    $text = $fallback['body']['text'];
                    [$state, $messageId] = $this->whatsapp->send($case->whatsapp_recipient, $text, $fallback);
                    if (SupportMessage::hasPayloadColumn()) {
                        $out = SupportMessage::findOrFail($id);
                        $out->text = $text;
                        $out->payload = ['interactive' => $fallback];
                        $out->save();
                    }
                } elseif (($interactive !== null || $sendImage !== null) && $state === 'failed') {
                    [$state, $messageId] = $this->whatsapp->send($case->whatsapp_recipient, $text);
                }
                SupportMessage::whereKey($id)->update(['whatsapp_state' => $state, 'whatsapp_message_id' => $messageId]);
                if ($state !== 'accepted') {
                    break;
                }
            }
            if ($case->source === 'messenger') {
                foreach (SupportMessage::whereKey(array_column($reservation['messages'], 0))->get() as $part) {
                    if (($part->payload['messenger_state'] ?? null) === 'sending') {
                        $part->payload = ['messenger_state' => 'cancelled'] + $part->payload;
                        $part->save();
                    }
                }
            }
            DB::transaction(function () use ($caseId, $original, $reservation, $state, $inboundId) {
                $case = SupportCase::lockForUpdate()->find($caseId);
                if (!$case || self::fingerprint($case) !== self::fingerprint($original)) {
                    return;
                }
                $plan = $reservation['plan'];
                $step = $reservation['step'];
                if ($case->source === 'messenger') {
                    if ((int) $case->messages()->where('author', 'customer')->max('id') !== $inboundId) {
                        return;
                    }
                    if ($state !== 'accepted') {
                        $step = null;
                        $plan['indicator'] = 'human';
                        $plan['reason'] = 'Revisar el envío de Messenger antes de responder.';
                    }
                }
                if ($case->mode === 'manual') {
                    if ($state === 'accepted') {
                        $case->whatsapp_bot_step = $step;
                        $prevCtx = is_array($case->whatsapp_context) ? $case->whatsapp_context : [];
                        $nextCtx = $this->composer->context($plan, $step);
                        $preserved = array_filter([
                            'post_order_assist' => $prevCtx['post_order_assist'] ?? true,
                            'order_intake_after_id' => $prevCtx['order_intake_after_id'] ?? null,
                            'order_branch_id' => $prevCtx['order_branch_id'] ?? ($case->agencia_id ? (int) $case->agencia_id : null),
                        ], fn ($v) => $v !== null);
                        if (empty($nextCtx['branch_id']) && !empty($preserved['order_branch_id']) && empty($nextCtx['pending'])) {
                            $nextCtx['branch_id'] = $preserved['order_branch_id'];
                            $nextCtx['branch_confirmed'] = true;
                        }
                        $merged = array_replace($nextCtx, $preserved);
                        $case->whatsapp_context = $merged ?: null;
                        $retention = max(1, min(168, (int) config('services.whatsapp_webhook.context_hours', 48)));
                        $case->whatsapp_context_expires_at = $merged ? now()->addHours($retention) : null;
                        $case->save();
                    }
                    return;
                }
                $indicator = $plan['indicator'] ?? (in_array($step, ['branch', 'product', 'order'], true) ? 'waiting' : 'automatic');
                $case->whatsapp_indicator = $reservation['ai'] && $indicator === 'automatic' ? 'ai' : $indicator;
                $case->whatsapp_handoff_reason = $plan['reason'] ?? null;
                if ($step === null) {
                    $case->mode = 'manual';
                    $case->whatsapp_bot_step = null;
                    $case->status = 'pending';
                    $branchId = $plan['branch'] ?? null;
                    if (!$case->agencia_id && $branchId && Agencia::where('status', 'ACTIVO')->whereKey($branchId)->exists()) {
                        $case->agencia_id = $branchId;
                    }
                } elseif ($state === 'accepted') {
                    $case->whatsapp_bot_step = $step;
                }
                if ($state === 'accepted' || $step === null) {
                    $context = $this->composer->context($plan, $step);
                    $case->whatsapp_context = $context ?: null;
                    $retention = max(1, min(168, (int) config('services.whatsapp_webhook.context_hours', 48)));
                    $case->whatsapp_context_expires_at = $context ? now()->addHours($retention) : null;
                }
                $case->save();
            });
            $this->realtime->notify([['id' => $caseId, 'branch' => $case->agencia_id,
                'message_ids' => array_column($reservation['messages'], 0)]]);
        } finally {
            $lock->release();
        }
    }

    public static function fingerprint(SupportCase $case): string
    {
        return hash('sha256', json_encode([
            $case->mode, $case->status, $case->agencia_id, $case->whatsapp_bot_step,
            $case->getRawOriginal('whatsapp_context'), $case->whatsapp_last_inbound,
        ]));
    }

    public function canRespond(SupportCase $case): bool
    {
        if ($case->is_vendor) {
            return false;
        }
        if ($case->source === 'messenger') {
            return $this->messenger->canAutomate($case);
        }
        if (!$this->enabled() || $case->status === 'resolved'
            || $case->whatsapp_phone_id !== $this->whatsapp->phoneId() || !$case->whatsapp_recipient
            || $case->whatsapp_last_inbound <= now()->timestamp - 86400) {
            return false;
        }
        if ($case->mode === 'bot') {
            return true;
        }

        return app(WhatsAppOrderIntake::class)->isPostOrderAssistEligibleCase($case);
    }

    public function currentInbound(SupportCase $case, int $inboundId): ?SupportMessage
    {
        $inbound = $case->messages()->where('author', 'customer')->latest('id')->first();
        if ($case->source === 'messenger' && $case->messages()->whereIn('author', ['system', 'agent'])
            ->where('id', '>', $inboundId)->exists()) {
            return null;
        }

        return $inbound?->id === $inboundId && !$case->messages()->where('author', 'bot')->where('id', '>', $inboundId)->exists()
            ? $inbound : null;
    }
}
