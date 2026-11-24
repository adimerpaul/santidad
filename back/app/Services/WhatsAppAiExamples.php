<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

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

    public function suggest(string $example, string $topic): void
    {
        if (preg_match('/[\d@]|https?:|www\./iu', $example) || $this->language->detect($example) !== ['desconocida']) {
            throw ValidationException::withMessages(['example' => 'Usa una pregunta genérica que el bot todavía no reconoce, sin números, correos ni enlaces.']);
        }
        DB::table('whatsapp_ai_examples')->insertOrIgnore([
            'question_hash' => $this->hash($example), 'example' => trim($example), 'topic' => $topic,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function latest()
    {
        return DB::table('whatsapp_ai_examples')->latest('id')->limit(25)->get(['id', 'example', 'topic', 'approved']);
    }

    public function approve(int $id, bool $approved): bool
    {
        $row = DB::table('whatsapp_ai_examples')->where('id', $id);
        if (!$row->exists()) {
            return false;
        }
        $row->update(['approved' => $approved, 'updated_at' => now()]);
        return true;
    }

    private function hash(string $text): string
    {
        return hash_hmac('sha256', $this->language->normalize($text), (string) config('app.key'));
    }
}
