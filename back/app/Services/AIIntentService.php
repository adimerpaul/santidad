<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;

class AIIntentService
{
    public const MODELS = ['@cf/openai/gpt-oss-120b', '@cf/openai/gpt-oss-20b', '@cf/ibm-granite/granite-4.0-h-micro'];

    public function settings(): array
    {
        $saved = Cache::remember('whatsapp-cloudflare-settings', 30, function () {
            return Schema::hasTable('whatsapp_ai_settings') ? (array) DB::table('whatsapp_ai_settings')->where('id', 1)->first() : [];
        });
        return [
            'enabled' => (bool) ($saved['enabled'] ?? config('services.whatsapp_ai.enabled', false)),
            'messenger_enabled' => (bool) ($saved['messenger_enabled'] ?? false),
            'messenger_profiles' => (bool) ($saved['messenger_profiles'] ?? false),
            'model' => $saved['model'] ?? config('services.whatsapp_ai.model', self::MODELS[0]),
            'fallback_model' => $saved['fallback_model'] ?? config('services.whatsapp_ai.fallback_model', ''),
            'contingency' => (bool) ($saved['contingency'] ?? false),
            'limit' => (int) ($saved['daily_limit'] ?? config('services.whatsapp_ai.daily_neurons', 10000)),
        ];
    }

    public function configured(): bool
    {
        return config('services.whatsapp_ai.transport') === 'cloudflare_queue'
            && config('services.whatsapp_ai.provider') === 'cloudflare'
            && str_starts_with((string) config('services.whatsapp_ai.worker_url'), 'https://')
            && strlen((string) config('services.whatsapp_ai.shared_secret')) >= 64;
    }

    public function enabled(string $source = 'whatsapp'): bool
    {
        $settings = $this->settings();
        return $this->configured() && $settings[$source === 'messenger' ? 'messenger_enabled' : 'enabled'] && !$settings['contingency']
            && !Cache::has('whatsapp-cloudflare-circuit');
    }

    public function configure(array $settings): void
    {
        $channels = array_intersect_key($settings, array_flip(['messenger_enabled', 'messenger_profiles']));
        DB::table('whatsapp_ai_settings')->upsert([[
            'id' => 1, 'enabled' => $settings['enabled'], 'model' => $settings['model'],
            'daily_limit' => $settings['limit'], 'fallback_model' => $settings['fallback_model'] ?? '',
            'contingency' => $settings['contingency'] ?? false,
        ] + $channels], ['id'], ['enabled', 'model', 'daily_limit', 'fallback_model', 'contingency', ...array_keys($channels)]);
        Cache::forget('whatsapp-cloudflare-settings');
    }

    public function probe(): bool
    {
        return $this->configured() && app(CloudflareWhatsAppClient::class)->request('/probe', [
            'model' => $this->settings()['model'],
        ])?->successful();
    }

    public function reserve(string $callId, ?string $eventId): bool
    {
        return DB::transaction(function () use ($callId, $eventId) {
            if ($eventId) {
                DB::table('whatsapp_ai_events')->where('id', $eventId)->lockForUpdate()->first();
            }
            if (DB::table('whatsapp_ai_calls')->where('id', $callId)->exists()) {
                return false;
            }
            if ($eventId && DB::table('whatsapp_ai_calls')->where('event_id', $eventId)->count()
                >= max(1, min(3, (int) config('services.whatsapp_ai.max_model_calls', 3)))) {
                return false;
            }
            $day = now('UTC')->toDateString();
            $key = "cf:$day:budget";
            $reserve = max(1, (int) config('services.whatsapp_ai.reserve_neurons', 100));
            DB::table('whatsapp_ai_limits')->insertOrIgnore(['bucket' => $key, 'used' => 0, 'expires_at' => now('UTC')->addDays(7)]);
            $budget = DB::table('whatsapp_ai_limits')->where('bucket', $key);
            if ($budget->lockForUpdate()->value('used') + $reserve > $this->settings()['limit']) {
                return false;
            }
            $budget->increment('used', $reserve);
            DB::table('whatsapp_ai_calls')->insert([
                'id' => $callId, 'event_id' => $eventId, 'day' => $day, 'reserved' => $reserve,
                'reported' => false, 'created_at' => now(), 'updated_at' => now(),
            ]);
            return true;
        }, 3);
    }

    public function usage(string $callId, array $usage): void
    {
        DB::transaction(function () use ($callId, $usage) {
            $call = DB::table('whatsapp_ai_calls')->where('id', $callId)->lockForUpdate()->first();
            abort_unless($call, 404);
            if ($call->reported) {
                return;
            }
            DB::table('whatsapp_ai_calls')->where('id', $callId)->update(['reported' => true, 'updated_at' => now()]);
            foreach (['prompt_tokens', 'completion_tokens', 'neurons', 'latency_ms', 'errors', 'invalid'] as $metric) {
                if (isset($usage[$metric])) {
                    $this->record($metric, (int) ceil($usage[$metric]), $call->day);
                }
            }
            $this->record('requests', 1, $call->day);
            if (isset($usage['neurons'])) {
                DB::table('whatsapp_ai_limits')->where('bucket', "cf:$call->day:budget")
                    ->increment('used', (int) ceil($usage['neurons']) - $call->reserved);
            }
            if ($call->event_id && !empty($usage['errors'])) {
                Cache::add('whatsapp-cloudflare-failures', 0, 300);
                if (Cache::increment('whatsapp-cloudflare-failures') >= 3) {
                    Cache::put('whatsapp-cloudflare-circuit', true, 60);
                }
            } elseif ($call->event_id) {
                Cache::forget('whatsapp-cloudflare-failures');
            }
            $used = (int) DB::table('whatsapp_ai_limits')->where('bucket', "cf:$call->day:budget")->value('used');
            foreach ([70, 85, 95] as $percent) {
                if ($this->settings()['limit'] > 0 && $used * 100 >= $this->settings()['limit'] * $percent
                    && Cache::add("cf:$call->day:alert:$percent", true, 86400)) {
                    Log::warning('WhatsApp IA presupuesto', ['percent' => $percent]);
                }
            }
        }, 3);
    }

    public function record(string $metric, int $value = 1, ?string $day = null): void
    {
        $day ??= now('UTC')->toDateString();
        $key = "cf:$day:$metric";
        DB::table('whatsapp_ai_limits')->insertOrIgnore(['bucket' => $key, 'used' => 0, 'expires_at' => now('UTC')->addDays(7)]);
        DB::table('whatsapp_ai_limits')->where('bucket', $key)->increment('used', $value);
    }

    public function summary(): array
    {
        $metrics = [];
        $day = now('UTC')->toDateString();
        $buckets = DB::table('whatsapp_ai_limits')->where('bucket', 'like', "cf:$day:%")->pluck('used', 'bucket');
        foreach (['requests', 'prompt_tokens', 'completion_tokens', 'neurons', 'budget', 'latency_ms', 'success', 'errors',
            'invalid', 'fallback', 'human', 'unresolved', 'tools', 'products', 'hours'] as $metric) {
            $metrics[$metric] = (int) ($buckets["cf:$day:$metric"] ?? 0);
        }
        $states = [];
        if (Schema::hasTable('whatsapp_ai_events')) {
            $todayStates = DB::table('whatsapp_ai_events')
                ->where('updated_at', '>=', now('UTC')->startOfDay())
                ->selectRaw('state, COUNT(*) as total')
                ->groupBy('state')
                ->pluck('total', 'state')
                ->all();
            $activeStates = DB::table('whatsapp_ai_events')
                ->whereIn('state', ['pending', 'accepted', 'unknown', 'processing', 'sending'])
                ->selectRaw('state, COUNT(*) as total')
                ->groupBy('state')
                ->pluck('total', 'state')
                ->all();
            $states = array_replace($todayStates, $activeStates);
        }
        return $metrics + [
            'models' => self::MODELS, 'settings' => $this->settings(), 'enabled' => $this->enabled(),
            'configured' => $this->configured(), 'circuit_open' => Cache::has('whatsapp-cloudflare-circuit'),
            'events' => $states, 'budget_estimated' => true,
            'recent_events' => Schema::hasTable('whatsapp_ai_events')
                ? DB::table('whatsapp_ai_events')->whereIn('state', ['unknown', 'sending', 'failed', 'pending'])
                    ->orderByDesc('updated_at')->limit(10)->get(['id', 'state', 'error', 'updated_at']) : [],
        ];
    }
}
