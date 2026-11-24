<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AIIntentService
{
    public const MODELS = ['@cf/ibm-granite/granite-4.0-h-micro', '@cf/openai/gpt-oss-20b'];

    private function configured(): bool
    {
        return config('services.whatsapp_ai.provider') === 'cloudflare'
            && preg_match('/\A[a-f0-9]{32}\z/i', (string) config('services.whatsapp_ai.account_id'))
            && filled(config('services.whatsapp_ai.api_key'))
            && in_array($this->settings()['model'], self::MODELS, true);
    }

    public function settings(): array
    {
        $saved = Cache::remember('whatsapp-cloudflare-settings', 30, function () {
            $value = Schema::hasTable('whatsapp_ai_settings') ? DB::table('whatsapp_ai_settings')->where('id', 1)->first() : null;

            return $value ? ['enabled' => (bool) $value->enabled, 'model' => $value->model, 'limit' => (int) $value->daily_limit] : [];
        });
        return $saved + [
            'enabled' => (bool) config('services.whatsapp_ai.enabled'),
            'model' => config('services.whatsapp_ai.model'),
            'limit' => (int) config('services.whatsapp_ai.daily_neurons', 10000),
        ];
    }

    public function configure(array $settings): void
    {
        DB::table('whatsapp_ai_settings')->upsert([[
            'id' => 1, 'enabled' => $settings['enabled'], 'model' => $settings['model'], 'daily_limit' => $settings['limit'],
        ]], ['id'], ['enabled', 'model', 'daily_limit']);
        Cache::forget('whatsapp-cloudflare-settings');
    }

    public function probe(): bool
    {
        if (!$this->configured() || Cache::has('whatsapp-cloudflare-circuit')) {
            return false;
        }

        $model = $this->settings()['model'];
        $body = [
            'messages' => [['role' => 'user', 'content' => 'Prueba ficticia de conectividad. Responde OK.']],
            'max_tokens' => max(64, min(1024, (int) config('services.whatsapp_ai.max_output_tokens', 256))),
        ];
        $timeout = max(1, min(10, (int) config('services.whatsapp_ai.timeout', 4)));
        for ($slot = 0; $slot < max(1, min(5, (int) config('services.whatsapp_ai.concurrency', 2))); $slot++) {
            $lock = Cache::lock("whatsapp-cloudflare-slot-$slot", $timeout + 5);
            if (!$lock->get()) {
                continue;
            }
            try {
                $budgetBucket = $this->bucket('budget');
                $reserved = $this->reserve($budgetBucket);
                if (!$reserved) {
                    return false;
                }
                $started = hrtime(true);
                $this->record('requests');
                $account = config('services.whatsapp_ai.account_id');
                $response = Http::withToken(config('services.whatsapp_ai.api_key'))->withoutRedirecting()
                    ->connectTimeout(2)->timeout($timeout)
                    ->post("https://api.cloudflare.com/client/v4/accounts/$account/ai/run/$model", $body);
                if (!$response->successful() || $response->json('success') !== true) {
                    $this->record('errors');
                    if (in_array($response->status(), [401, 403, 429], true)) {
                        Cache::put('whatsapp-cloudflare-circuit', true, 60);
                    }
                    return false;
                }
                foreach (['prompt_tokens', 'completion_tokens', 'neurons'] as $metric) {
                    $value = $response->json("result.usage.$metric");
                    if (is_numeric($value) && $value >= 0) {
                        $this->record($metric, (int) ceil($value));
                        if ($metric === 'neurons') {
                            $this->reconcile($budgetBucket, $reserved, (int) ceil($value));
                        }
                    }
                }
                $content = $response->json('result.choices.0.message.content') ?? $response->json('result.response');
                if (!is_string($content) || trim($content) === '') {
                    $this->record('invalid');
                    return false;
                }

                return true;
            } catch (ConnectionException) {
                $this->record('errors');
                return false;
            } finally {
                if (isset($started)) {
                    $this->record('latency_ms', (int) ((hrtime(true) - $started) / 1_000_000));
                }
                $lock->release();
            }
        }
        return false;
    }

    private function reserve(string $daily): int
    {
        $limit = max(0, $this->settings()['limit']);
        $reserve = max(1, (int) config('services.whatsapp_ai.reserve_neurons', 100));
        $perMinute = max(1, (int) config('services.whatsapp_ai.per_user_per_minute', 2));
        $now = now('UTC');
        $minute = 'cf:case:0:' . $now->format('YmdHi');

        return DB::transaction(function () use ($daily, $minute, $now, $limit, $reserve, $perMinute) {
            DB::table('whatsapp_ai_limits')->insertOrIgnore([
                ['bucket' => $daily, 'used' => 0, 'expires_at' => $now->copy()->addDays(7)],
                ['bucket' => $minute, 'used' => 0, 'expires_at' => $now->copy()->addMinutes(2)],
            ]);
            $day = DB::table('whatsapp_ai_limits')->where('bucket', $daily);
            $probe = DB::table('whatsapp_ai_limits')->where('bucket', $minute);
            if ($day->lockForUpdate()->value('used') > $limit - $reserve || $probe->lockForUpdate()->value('used') >= $perMinute) {
                return 0;
            }
            $day->increment('used', $reserve);
            $probe->increment('used');
            return $reserve;
        }, 3);
    }

    private function reconcile(string $key, int $reserved, int $real): void
    {
        $bucket = DB::table('whatsapp_ai_limits')->where('bucket', $key);
        if ($real >= $reserved) {
            $bucket->increment('used', $real - $reserved);
        } else {
            $bucket->where('used', '>=', $reserved - $real)->decrement('used', $reserved - $real);
        }
        $limit = $this->settings()['limit'];
        $used = (int) $bucket->value('used');
        foreach ([70, 85, 95] as $percent) {
            if ($limit > 0 && $used * 100 >= $limit * $percent && Cache::add("$key:alert-$percent", true, 86400)) {
                Log::warning('WhatsApp IA: umbral diario alcanzado', ['percent' => $percent, 'neurons' => $used]);
            }
        }
    }

    private function record(string $metric, int $value = 1): void
    {
        $bucket = $this->bucket($metric);
        DB::table('whatsapp_ai_limits')->insertOrIgnore(['bucket' => $bucket, 'used' => 0, 'expires_at' => now('UTC')->addDays(7)]);
        DB::table('whatsapp_ai_limits')->where('bucket', $bucket)->increment('used', $value);
    }

    public function summary(): array
    {
        $metrics = [];
        foreach (['requests', 'prompt_tokens', 'completion_tokens', 'neurons', 'budget', 'latency_ms', 'success', 'errors', 'invalid', 'fallback', 'human', 'unresolved', 'tools'] as $name) {
            $metrics[$name] = (int) DB::table('whatsapp_ai_limits')->where('bucket', $this->bucket($name))->value('used');
        }
        return $metrics + ['models' => self::MODELS, 'settings' => $this->settings(), 'enabled' => false,
            'configured' => $this->configured(), 'circuit_open' => Cache::has('whatsapp-cloudflare-circuit')];
    }

    private function bucket(string $metric): string
    {
        return 'cf:' . now('UTC')->toDateString() . ':' . $metric;
    }
}
