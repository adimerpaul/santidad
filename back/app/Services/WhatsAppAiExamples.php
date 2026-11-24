<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WhatsAppAiExamples
{
    public function __construct(private WhatsAppIntentDetector $language)
    {
    }

    public function lookup(string $text): ?string
    {
        if (!Schema::hasTable('whatsapp_ai_examples')) {
            return null;
        }
        $topic = DB::table('whatsapp_ai_examples')->where('approved', true)->where('question_hash', $this->hash($text))->value('topic');

        return in_array($topic, WhatsAppIntentDetector::OPERATIONAL, true) ? $topic : null;
    }

    private function hash(string $text): string
    {
        return hash_hmac('sha256', $this->language->normalize($text), (string) config('app.key'));
    }
}
