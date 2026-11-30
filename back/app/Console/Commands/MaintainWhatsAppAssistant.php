<?php

namespace App\Console\Commands;

use App\Services\AIIntentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MaintainWhatsAppAssistant extends Command
{
    protected $signature = 'whatsapp:assistant {action : prune, metrics o probe}';
    protected $description = 'Limpia contexto vencido o consulta el estado agregado del asistente';

    public function handle(AIIntentService $ai): int
    {
        if ($this->argument('action') === 'prune') {
            $expired = DB::table('support_cases')->where('whatsapp_context_expires_at', '<=', now());
            $contexts = $expired->update([
                'whatsapp_context' => null, 'whatsapp_context_expires_at' => null,
                'whatsapp_bot_step' => DB::raw("CASE WHEN whatsapp_bot_step IS NULL THEN NULL ELSE 'conversation' END"),
            ]);
            DB::table('whatsapp_ai_limits')->where('expires_at', '<=', now('UTC'))->delete();
            if (\Illuminate\Support\Facades\Schema::hasTable('whatsapp_ai_nonces')) {
                DB::table('whatsapp_ai_nonces')->where('expires_at', '<=', now())->delete();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('whatsapp_ai_calls')) {
                DB::table('whatsapp_ai_calls')->where('created_at', '<=', now()->subDays(7))->delete();
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('whatsapp_ai_events')) {
                DB::table('whatsapp_ai_events')
                    ->whereIn('state', ['completed', 'cancelled', 'fallback', 'failed'])
                    ->where('updated_at', '<=', now()->subDays(7))
                    ->delete();
            }
            $this->info("Contextos eliminados: $contexts");
            return self::SUCCESS;
        }
        if ($this->argument('action') === 'metrics') {
            $rows = DB::table('support_cases')->where('source', 'whatsapp')->whereNotNull('whatsapp_indicator')
                ->select('whatsapp_indicator')->selectRaw('COUNT(*) as total')->groupBy('whatsapp_indicator')->get();
            $this->table(['Estado', 'Casos'], $rows->map(fn ($row) => [$row->whatsapp_indicator, $row->total]));
            return self::SUCCESS;
        }
        if ($this->argument('action') === 'probe') {
            if ($ai->probe()) {
                $this->info('Cloudflare respondió a la prueba ficticia.');
                return self::SUCCESS;
            }
            $this->error('Cloudflare no respondió. Revisa las credenciales, el modelo y el presupuesto.');
            return self::FAILURE;
        }
        $this->error('Acción inválida. Usa prune, metrics o probe.');

        return self::FAILURE;
    }
}
