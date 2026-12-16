<?php

namespace App\Services;

use App\Models\SupportCase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class CloudflareWhatsAppDispatcher
{
    public function __construct(private AIIntentService $ai, private WhatsAppSupportBot $bot, private WhatsAppIntentDetector $language,
        private CloudflareWhatsAppClient $client)
    {
    }

    public function dispatch(int $caseId, int $messageId, ?string $choice, ?array $location): bool
    {
        if (!Schema::hasTable('whatsapp_ai_events')) {
            return false;
        }
        $existing = DB::table('whatsapp_ai_events')->where('message_id', $messageId)->first();
        $case = SupportCase::find($caseId);
        if (!$case || $case->is_vendor || (!$existing && !$this->ai->enabled($case->source))) {
            return false;
        }
        $message = $case && $this->bot->canRespond($case) ? $this->bot->currentInbound($case, $messageId) : null;
        if (!$message) {
            return true;
        }
        if ($case->mode === 'manual'
            && !app(WhatsAppOrderIntake::class)->canAnswerPostOrderMessage($case, $message->text, $choice, $location)) {
            return true;
        }
        if ($existing?->state === 'fallback') {
            return false;
        }
        if (!$existing && app(WhatsAppOrderIntake::class)->detect($message->text) !== null) {
            return false;
        }
        if (!$existing && $choice === null && $location === null
            && app(WhatsAppInterdepartmentalShipping::class)->request($case, $message->text) !== null) {
            return false;
        }
        $topics = $this->language->detect($message->text);
        if (!$existing && array_intersect($topics, ['urgencia', 'farmaceutica', 'manipulacion', 'queja', 'humano', 'seguimiento'])) {
            return false;
        }
        if (!$existing) {
            DB::table('whatsapp_ai_events')->insertOrIgnore([
                'id' => (string) Str::uuid(), 'case_id' => $caseId, 'message_id' => $messageId, 'state' => 'pending',
                'payload' => Crypt::encryptString(json_encode(['choice' => $choice, 'location' => $location])),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $existing = DB::table('whatsapp_ai_events')->where('message_id', $messageId)->first();
        }
        // Repeated Meta delivery can republish the same opaque event; the consumer claims it once.
        if (!in_array($existing->state, ['pending', 'unknown'], true)) {
            return true;
        }
        $lock = \Illuminate\Support\Facades\Cache::lock("whatsapp-publish:$existing->id", 10);
        if (!$lock->get()) {
            return true;
        }
        try {
            $response = $this->client->request('/events', [
                'version' => 1, 'event_id' => $existing->id, 'type' => 'message',
                'created_at' => $existing->created_at,
            ]);
            $state = $response?->successful() ? 'accepted' : 'unknown';
            // A signed producer rejects these requests before touching its queue.
            if ($response && in_array($response->status(), [401, 403, 413, 422, 429], true)) {
                $state = 'fallback';
            }
            $changed = DB::table('whatsapp_ai_events')->where('id', $existing->id)
                ->whereIn('state', ['pending', 'unknown'])->update(['state' => $state, 'updated_at' => now()]);
            if ($changed && $state === 'fallback') {
                $this->ai->record('fallback');
                return false;
            }
            return true;
        } finally {
            $lock->release();
        }
    }
}
