<?php

namespace App\Services;

use App\Models\SupportCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

class WhatsAppAiContext
{
    private const POLICY_LOCAL = ['urgencia', 'farmaceutica', 'manipulacion', 'queja', 'humano', 'seguimiento'];
    private const SAFE_CUSTOMER_PLACEHOLDERS = [
        'contacto de whatsapp', 'contacto de messenger', 'cliente de prueba', 'cliente web', 'cliente comun', 'cliente común',
    ];
    private const PROTECTED_WORDS = [
        'central', 'norte', 'sur', 'este', 'oeste', 'casco', 'terminal', 'young', 'bolivar', 'potosi',
        'santidad', 'divina', 'farmacia', 'farmacias', 'oruro', 'bolivia', 'sucursal', 'matriz',
    ];

    public function __construct(
        private WhatsAppIntentDetector $language,
        private WhatsAppBranchDirectory $directory,
        private WhatsAppProductCatalog $catalog,
    ) {
    }

    public function sanitize(string $text, ?string $customerName = null): string
    {
        $clean = mb_substr(trim($text), 0, 500);
        if ($clean === '') {
            return '';
        }

        // 1. Strip emails and external URLs
        $clean = preg_replace('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/iu', '', $clean);
        $clean = preg_replace('#https?://\S+#iu', '', $clean);

        // 2. Strip self-introductions ("Soy Alicia", "Me llamo Juan Pérez", "Mi nombre es Ana")
        $clean = preg_replace(
            '/\b(?:soy|me\s+llamo|mi\s+nombre\s+es|le\s+habla|te\s+habla)\s+[a-záéíóúñü]{2,24}(?:\s+[a-záéíóúñü]{2,24})?(?=\s|[.,;!?0-9]|$)/iu',
            '',
            $clean
        );

        // 3. Strip known customer profile name tokens if present
        if ($customerName !== null && trim($customerName) !== '') {
            $lowerProfile = Str::lower(trim($customerName));
            if (!in_array($lowerProfile, self::SAFE_CUSTOMER_PLACEHOLDERS, true)) {
                $branchWords = collect($this->directory->active())
                    ->flatMap(fn ($b) => preg_split('/\s+/', $this->language->normalize((string) $b->nombre)))
                    ->filter(fn ($w) => strlen($w) >= 3)
                    ->all();
                $ignore = array_unique(array_merge(self::PROTECTED_WORDS, $branchWords));
                foreach (preg_split('/[^\p{L}]+/u', $customerName, -1, PREG_SPLIT_NO_EMPTY) as $token) {
                    $norm = $this->language->normalize($token);
                    if (mb_strlen($token) >= 3 && !in_array($norm, $ignore, true)) {
                        $clean = preg_replace('/\b' . preg_quote($token, '/') . '\b/iu', '', $clean);
                    }
                }
            }
        }

        // 4. Strip phone numbers, CI/NIT and long numeric IDs (6+ digits), keeping ISO dates and commercial quantities/times
        $clean = preg_replace('/(?<!\d)(?!\d{4}-\d{1,2}-\d{1,2}\b)(?:\+?\d[\d\s-]{5,16}\d)(?!\d)/u', '', $clean);

        // 5. Collapse whitespace and dangling punctuation
        $clean = preg_replace('/\s{2,}/u', ' ', trim((string) $clean));
        $clean = trim((string) preg_replace('/(?:\s*[.,;]\s*)+$/u', '', (string) $clean));

        return $clean;
    }

    public function project(SupportCase $case, string $text, array $history = []): array
    {
        $local = $this->language->detect($text);
        $normalized = $this->language->normalize(mb_substr($text, 0, 500));
        $sanitized = $this->sanitize($text, $case->customer_name ?? null);

        $isMenuCommand = in_array($normalized, ['0', 'menu'], true)
            || ($case->whatsapp_bot_step === 'menu' && preg_match('/^[1-4]$/', $normalized) === 1);
        $hasPolicyRoute = (bool) array_intersect($local, self::POLICY_LOCAL);
        $hasIntakeRoute = app(WhatsAppOrderIntake::class)->detect($text) !== null;
        $hasRestrictedProduct = !$hasPolicyRoute && !$hasIntakeRoute && $this->catalog->hasRestrictedMatch($text);

        $memoryRaw = $case->whatsapp_context_expires_at?->isFuture() ? ($case->whatsapp_context ?? []) : [];
        $isPureProductRejection = false;
        if ((!$hasPolicyRoute && !$hasIntakeRoute && !$hasRestrictedProduct)
            && (!empty($memoryRaw['product_id']) || !empty($memoryRaw['product_choices']))
            && WhatsAppIntentDetector::isProductRejectionText($normalized)
        ) {
            $excludedIds = array_filter([
                ...array_map('intval', $memoryRaw['rejected_product_ids'] ?? []),
                (int) ($memoryRaw['product_id'] ?? 0),
                ...array_map('intval', $memoryRaw['product_choices'] ?? []),
            ]);
            $afterRejection = WhatsAppIntentDetector::stripProductRejectionPhrase($normalized);
            $newMatches = $afterRejection !== ''
                ? $this->catalog->search($afterRejection)->reject(fn ($p) => in_array((int) $p->id, $excludedIds, true))
                : collect();
            $isPureProductRejection = $newMatches->isEmpty();
        }
        $isUnmatchedFollowUpProduct = !$hasPolicyRoute && !$hasIntakeRoute && !$hasRestrictedProduct && !$isPureProductRejection
            && ($memoryRaw['pending'] ?? null) === 'product'
            && !empty($memoryRaw['rejected_product_ids'])
            && !array_intersect($local, ['horario', 'abierta', 'direccion', 'sucursales', 'cercana', 'promociones', 'delivery', 'pagos', 'saludo', 'agradecimiento', 'despedida', 'identidad'])
            && $this->catalog->search($text)->reject(fn ($p) => in_array((int) $p->id, array_map('intval', $memoryRaw['rejected_product_ids']), true))->isEmpty();

        $localReason = match (true) {
            $hasIntakeRoute => 'order_or_branch_intake',
            $hasPolicyRoute => 'clinical_or_handoff_policy',
            $hasRestrictedProduct => 'restricted_product_policy',
            $isMenuCommand || $isPureProductRejection || $isUnmatchedFollowUpProduct => 'interactive_menu',
            default => null,
        };

        $rawTokens = preg_split('/\s+/', $this->language->normalize($sanitized), -1, PREG_SPLIT_NO_EMPTY);
        $signals = array_slice(array_values(array_unique(array_filter(
            $rawTokens,
            fn ($word) => strlen($word) >= 2 && !preg_match('/^\d{6,}$/', $word)
        ))), 0, 20);

        $activeBranches = $this->directory->active();

        $rememberedBranch = !empty($memoryRaw['branch_id'])
            ? $activeBranches->firstWhere('id', (int) $memoryRaw['branch_id'])
            : null;
        $rememberedProduct = !empty($memoryRaw['product_id'])
            ? $this->catalog->find((int) $memoryRaw['product_id'])
            : null;

        $choiceLabels = [];
        if (!empty($memoryRaw['product_choices']) && is_array($memoryRaw['product_choices'])) {
            foreach (array_values($memoryRaw['product_choices']) as $idx => $choiceId) {
                $found = $this->catalog->find((int) $choiceId);
                if ($found) {
                    $choiceLabels[] = ($idx + 1) . '. ' . $found->nombre;
                }
            }
        }

        $pending = in_array($memoryRaw['pending'] ?? null, ['product', 'product_branch', 'branch', 'presentation', 'time', 'location'], true)
            ? $memoryRaw['pending']
            : null;

        $sanitizedHistory = $this->resolveHistory($case, $text, $history);

        return [
            'skip' => false,
            'local' => $localReason !== null,
            'local_reason' => $localReason,
            'message' => $sanitized !== '' ? $sanitized : mb_substr($normalized, 0, 120),
            'signals' => $signals,
            'intents' => $local,
            'query' => implode(' ', array_slice($rawTokens, 0, 32)),
            'fecha_actual' => CarbonImmutable::now(WhatsAppBranchDirectory::ZONE)->toDateString(),
            'branches' => $activeBranches->pluck('nombre')->take(15)->values()->all(),
            'history' => $sanitizedHistory,
            'memory' => array_filter([
                'branch' => $rememberedBranch?->nombre,
                'branch_confirmed' => !empty($memoryRaw['branch_confirmed']),
                'product' => $rememberedProduct?->nombre,
                'product_choices' => $choiceLabels ?: null,
                'pending' => $pending,
                'ambiguous_time' => $memoryRaw['ambiguous_time'] ?? null,
                'date' => $memoryRaw['date'] ?? null,
                'time' => $memoryRaw['time'] ?? null,
                'quantity' => $memoryRaw['quantity'] ?? null,
                'budget_bs' => $memoryRaw['budget'] ?? null,
                'topics' => array_values(array_intersect($memoryRaw['intents'] ?? [], WhatsAppIntentDetector::OPERATIONAL)) ?: null,
            ], fn ($v) => $v !== null && $v !== false),
            'context' => [
                'topics' => array_values(array_intersect($memoryRaw['intents'] ?? [], WhatsAppIntentDetector::OPERATIONAL)),
                'has_product' => $rememberedProduct !== null,
                'has_branch' => $rememberedBranch !== null,
                'pending' => $pending,
            ],
        ];
    }

    private function resolveHistory(SupportCase $case, string $currentText, array $explicitHistory): array
    {
        $items = [];
        if ($explicitHistory) {
            foreach (array_slice($explicitHistory, -6) as $turn) {
                $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
                $content = $role === 'user'
                    ? $this->sanitize((string) ($turn['content'] ?? ''), $case->customer_name ?? null)
                    : mb_substr(trim((string) ($turn['content'] ?? '')), 0, 350);
                if ($content !== '') {
                    $items[] = ['role' => $role, 'content' => $content];
                }
            }
            return $items;
        }

        if (!$case->exists) {
            return [];
        }

        $recent = $case->messages()
            ->whereIn('author', ['customer', 'bot'])
            ->orderByDesc('id')
            ->limit(7)
            ->get()
            ->reverse()
            ->values();

        // Exclude the current inbound message at the tail if already persisted
        if ($recent->isNotEmpty() && $recent->last()->author === 'customer' && trim((string) $recent->last()->text) === trim($currentText)) {
            $recent->pop();
        }

        foreach ($recent->take(-6) as $msg) {
            if ($case->source === 'messenger' && ($msg->author === 'bot'
                ? ($msg->payload['messenger_state'] ?? null) !== 'accepted'
                : !empty($msg->payload['messenger_images']))) {
                continue;
            }
            $role = $msg->author === 'bot' ? 'assistant' : 'user';
            $content = $role === 'user'
                ? $this->sanitize((string) $msg->text, $case->customer_name ?? null)
                : mb_substr(trim((string) $msg->text), 0, 350);
            if ($content !== '') {
                $items[] = ['role' => $role, 'content' => $content];
            }
        }

        return $items;
    }
}
