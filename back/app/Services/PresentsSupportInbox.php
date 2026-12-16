<?php

namespace App\Services;

use App\Models\SupportCase;
use App\Models\SupportMessage;

trait PresentsSupportInbox
{
    private function present(SupportCase $case): array
    {
        $order = $case->order;
        $agencia = $case->agencia;
        return [
            'id' => $case->id,
            'name' => $case->customer_name,
            'initials' => $this->initials($case->customer_name),
            'avatar' => $case->source === 'messenger' && app(AIIntentService::class)->settings()['messenger_profiles']
                ? $case->messenger_avatar : null,
            'branch_id' => $case->agencia_id,
            'branch' => $agencia?->nombre ?? 'Sin asignar',
            'branch_label' => $agencia ? \App\Services\WhatsAppBranchDirectory::friendlyTitle($agencia, 32) : 'Sin asignar',
            'branch_address' => $agencia?->direccion,
            'source' => $case->source,
            'status' => $case->status,
            'mode' => $case->mode,
            'is_vendor' => (bool) $case->is_vendor,
            'vendor_company' => $this->vendorCompany($case),
            'tags' => $case->normalizedTags(),
            'bot_enabled' => $this->botEnabled($case),
            'bot_indicator' => $case->whatsapp_indicator,
            'bot_handoff_reason' => $case->whatsapp_handoff_reason,
            'at' => $case->updated_at->toISOString(),
            'preview' => $case->lastMessage ? $this->message($case->lastMessage) : null,
            'order' => $order ? [
                'number' => $order->order_number,
                'total' => $order->total,
                'items' => $order->relationLoaded('items')
                    ? $order->items->map(fn ($item) => ['id' => $item->id, 'text' => "{$item->quantity} × {$item->name} · Bs {$item->subtotal}"])
                    : [],
            ] : null,
        ];
    }

    private function botEnabled(SupportCase $case): bool
    {
        if ($case->is_vendor) {
            return false;
        }
        if ($case->source === 'messenger') {
            return app(AIIntentService::class)->settings()['messenger_enabled'] && filled(config('services.messenger_webhook.page_access_token'));
        }
        return $case->source === 'whatsapp' && app(\App\Services\WhatsAppSupportBot::class)->enabled();
    }

    private function vendorCompany(SupportCase $case): ?string
    {
        if (!$case->is_vendor) {
            return null;
        }
        $vendedor = $case->relationLoaded('vendedor')
            ? $case->vendedor
            : ($case->vendedor_id && \Illuminate\Support\Facades\Schema::hasTable('vendedors') ? $case->vendedor()->first() : null);
        if (!$vendedor) {
            return null;
        }
        $client = $vendedor->relationLoaded('client')
            ? $vendedor->client
            : ($vendedor->client_id && \Illuminate\Support\Facades\Schema::hasTable('clients') ? $vendedor->client()->first() : null);

        $name = trim((string) ($client?->nombreRazonSocial ?? ''));

        return $name !== '' ? $name : null;
    }

    private function initials(string $name): string
    {
        return collect(preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY))
            ->take(2)->map(fn ($word) => mb_strtoupper(mb_substr($word, 0, 1)))->implode('');
    }

    private function message(SupportMessage $message, bool $loadOperator = false): array
    {
        $operator = null;
        if ($message->author === 'agent') {
            if ($loadOperator) {
                $message->loadMissing('operator:id,name');
            }
            $operator = $message->relationLoaded('operator') ? $message->operator : null;
        }

        $payload = is_array($message->payload ?? null) ? $message->payload : [];
        $media = null;
        if (!empty($payload['media']['id']) && is_string($payload['media']['id'])) {
            $media = [
                'kind' => (string) ($payload['media']['kind'] ?? 'document'),
                'mime' => $payload['media']['mime'] ?? null,
                'filename' => $payload['media']['filename'] ?? null,
                'voice' => !empty($payload['media']['voice']),
                'url' => $this->signedMediaUrl(
                    (int) $message->support_case_id,
                    (int) $message->id,
                    (string) $payload['media']['id']
                ),
            ];
        }

        return [
            'id' => $message->id,
            'author' => $message->author,
            'author_name' => $operator?->name,
            'author_initials' => $operator?->name ? $this->initials($operator->name) : null,
            'text' => $message->text,
            'at' => $message->created_at->toISOString(),
            'whatsapp_state' => $message->whatsapp_state,
            'messenger_state' => $payload['messenger_state'] ?? null,
            'image' => $payload['image'] ?? null,
            'interactive' => $payload['interactive'] ?? null,
            'media' => $media,
            'images' => $payload['messenger_images'] ?? [],
        ];
    }

    private function signedMediaUrl(int $caseId, int $messageId, string $mediaId): string
    {
        $expires = now()->addHours(2)->timestamp;
        $sig = $this->mediaSignature($caseId, $messageId, $mediaId, $expires);

        return url("/api/support/cases/{$caseId}/messages/{$messageId}/media")
            . '?expires=' . $expires . '&sig=' . $sig;
    }

    private function mediaSignature(int $caseId, int $messageId, string $mediaId, int $expires): string
    {
        $secret = (string) (config('app.key') ?: 'santidad-support-media');

        return hash_hmac('sha256', "support-media:{$caseId}:{$messageId}:{$mediaId}:{$expires}", $secret);
    }
}
