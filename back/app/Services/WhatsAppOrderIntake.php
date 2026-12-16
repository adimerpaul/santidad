<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\Order;
use App\Models\SupportCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class WhatsAppOrderIntake
{
    public function __construct(
        private readonly WhatsAppBranchDirectory $directory,
        private readonly WhatsAppIntentDetector $language,
    ) {
    }

    public function detect(string $rawMessage): ?array
    {
        $trimmed = trim($rawMessage);
        if ($trimmed === '') {
            return null;
        }

        if ($orderIntake = $this->detectOrder($trimmed)) {
            return $orderIntake;
        }

        return $this->detectBranchConsultation($trimmed);
    }

    public function applyToCase(SupportCase $case, array $intake, string $fallbackName, bool $willDeliverToBot): void
    {
        if (($intake['kind'] ?? null) === 'order') {
            $orderId = isset($intake['order_id']) ? (int) $intake['order_id'] : 0;
            if ($orderId > 0) {
                $otherCases = SupportCase::where('order_id', $orderId)
                    ->where('id', '!=', $case->id)
                    ->lockForUpdate()
                    ->get();
                foreach ($otherCases as $other) {
                    if ($other->whatsapp_thread_key === null) {
                        if (SupportCase::hasCustomerTagsColumn()) {
                            $mergedTags = array_values(array_intersect(
                                SupportCase::CUSTOMER_TAGS,
                                array_merge($case->normalizedTags(), $other->normalizedTags())
                            ));
                            $case->customer_tags = $mergedTags ?: null;
                        }
                        $other->messages()->update(['support_case_id' => $case->id]);
                        $other->delete();
                    } else {
                        $other->order_id = null;
                        $other->save();
                    }
                }
                $case->order_id = $orderId;
            }
            if ($case->customer_name === 'Contacto de WhatsApp') {
                $candidateName = trim((string) ($intake['customer_name'] ?? ''));
                $case->customer_name = mb_substr($candidateName !== '' ? $candidateName : $fallbackName, 0, 160);
            }
        } elseif (($intake['kind'] ?? null) === 'branch_consultation' && $case->status === 'resolved') {
            $case->order_id = null;
        }

        $case->agencia_id = $intake['branch_id'] ?? null;
        $case->status = 'pending';
        $case->whatsapp_bot_step = null;

        if (($intake['kind'] ?? null) === 'order') {
            $afterId = $case->exists ? (int) ($case->messages()->max('id') ?? 0) : 0;
            $ctx = [
                'post_order_assist' => true,
                'order_intake_after_id' => $afterId,
            ];
            if (!empty($intake['branch_id'])) {
                $ctx['branch_id'] = (int) $intake['branch_id'];
                $ctx['branch_confirmed'] = true;
                $ctx['order_branch_id'] = (int) $intake['branch_id'];
            }
            $case->whatsapp_context = $ctx;
            $retention = max(1, min(168, (int) config('services.whatsapp_webhook.context_hours', 48)));
            $case->whatsapp_context_expires_at = now()->addHours($retention);
        } else {
            $case->whatsapp_context = null;
            $case->whatsapp_context_expires_at = null;
        }

        if ($willDeliverToBot) {
            $case->mode = 'bot';
            $case->whatsapp_indicator = 'human';
            $case->whatsapp_handoff_reason = $intake['reason'] ?? null;
        } else {
            $case->mode = 'manual';
            $case->whatsapp_indicator = 'human';
            $case->whatsapp_handoff_reason = $intake['reason'] ?? null;
        }
    }

    public function buildBotPlan(array $intake, ?SupportCase $case = null): array
    {
        $context = [];
        if (($intake['kind'] ?? null) === 'order') {
            $existingCtx = is_array($case?->whatsapp_context) ? $case->whatsapp_context : [];
            $context = [
                'post_order_assist' => true,
                'order_intake_after_id' => (int) ($existingCtx['order_intake_after_id'] ?? ($case?->exists ? ($case->messages()->max('id') ?? 0) : 0)),
            ];
            if (!empty($intake['branch_id'])) {
                $context['branch_id'] = (int) $intake['branch_id'];
                $context['branch_confirmed'] = true;
                $context['order_branch_id'] = (int) $intake['branch_id'];
            }
        }

        return [
            'reply' => [$intake['reply'], null],
            'introduce' => false,
            'context' => $context,
            'indicator' => 'human',
            'reason' => $intake['reason'] ?? 'Solicitud derivada al personal',
            'branch' => $intake['branch_id'] ?? null,
        ];
    }

    public function isPostOrderAssistEligibleCase(SupportCase $case): bool
    {
        if ($case->mode !== 'manual' || $case->status !== 'pending') {
            return false;
        }

        $ctx = is_array($case->whatsapp_context) ? $case->whatsapp_context : [];
        if (!empty($ctx['external_shipping'])) {
            return false;
        }
        if ($case->order_id === null && empty($ctx['post_order_assist'])) {
            return false;
        }

        if (!$case->exists) {
            return true;
        }

        $afterId = (int) ($ctx['order_intake_after_id'] ?? 0);
        if ($afterId > 0) {
            return !$case->messages()
                ->whereIn('author', ['agent', 'whatsapp_app'])
                ->where('id', '>', $afterId)
                ->exists();
        }

        $lastIntakeBotId = (int) ($case->messages()
            ->where('author', 'bot')
            ->where('text', 'like', '%Detalle de recepción:%')
            ->max('id') ?? 0);
        if ($lastIntakeBotId > 0) {
            return !$case->messages()
                ->whereIn('author', ['agent', 'whatsapp_app'])
                ->where('id', '>', $lastIntakeBotId)
                ->exists();
        }

        return !$case->messages()
            ->whereIn('author', ['agent', 'whatsapp_app'])
            ->where('created_at', '>=', now()->subHours(12))
            ->exists();
    }

    public function canAnswerPostOrderMessage(SupportCase $case, string $rawMessage, ?string $choice = null, ?array $location = null): bool
    {
        if (!$this->isPostOrderAssistEligibleCase($case)) {
            return false;
        }

        if (is_string($choice) && str_starts_with($choice, 'support:media:')) {
            return false;
        }

        if ($choice === null && $location === null && $this->detect($rawMessage) !== null) {
            return false;
        }
        if ($choice === null && $location === null && app(WhatsAppInterdepartmentalShipping::class)->detect($rawMessage) !== null) {
            return false;
        }

        // Delivery orders without an assigned branch ask the customer for their own GPS/address; never intercept GPS there.
        if ($location !== null) {
            return $case->agencia_id !== null;
        }

        if ($choice !== null && $choice !== '') {
            return (bool) preg_match('/^support:(?:prod|branch):\d+$/', $choice)
                || in_array($choice, [
                    'support:greet:branches',
                    'support:greet:hours',
                    'support:greet:products',
                    'support:product:branches',
                    'support:product:hours',
                    'support:product:promotions',
                ], true);
        }

        $norm = $this->language->normalize(mb_substr($rawMessage, 0, 500));
        if ($norm === '' || in_array($norm, ['0', 'menu'], true)) {
            return false;
        }

        // Let cashier handle direct order-coordination, payment proof, or delivery home-address messages.
        if (preg_match(
            '/\b(mi\s+pedido|el\s+pedido|del\s+pedido|sobre\s+el\s+pedido|ya\s+voy|estoy\s+yendo|en\s+camino|paso\s+a\s+recoger|voy\s+a\s+recoger|ya\s+pague|ya\s+transferi|transferencia|comprobante|confirmen\w*|me\s+confirma\w*|esta\s+listo|cambiar\s+el\s+pedido|cancelar|anular|mi\s+direccion\s+es|vivo\s+en|envien\w*\s+a)\b/',
            $norm
        )) {
            return false;
        }

        $intents = $this->language->detect($norm);
        if (array_intersect($intents, ['urgencia', 'farmaceutica', 'manipulacion', 'queja', 'humano', 'seguimiento', 'pedido'])) {
            return false;
        }

        $catalog = app(WhatsAppProductCatalog::class);
        if ($catalog->hasRestrictedMatch($rawMessage)) {
            return false;
        }

        $memory = $case->whatsapp_context_expires_at?->isFuture() ? ($case->whatsapp_context ?? []) : [];
        if (($memory['pending'] ?? null) === 'presentation' && (ctype_digit($norm) || preg_match('/\bel de \d+\b/', $norm))) {
            return true;
        }
        if (($memory['pending'] ?? null) === 'product_branch'
            && ($this->directory->match($norm, $this->directory->active())->isNotEmpty() || preg_match('/\b(todas|en que sucursal)\b/', $norm))) {
            return true;
        }
        if (!empty($memory['ambiguous_time']) && preg_match('/^(a[ .]*m[ .]*|p[ .]*m[ .]*|de la manana|de la tarde|de la noche)$/', $norm)) {
            return true;
        }
        if (!empty($memory['product_id']) && (
            in_array('precio', $intents, true)
            || preg_match('/^(?:el\s+)?precio\b|\bcuanto\s+(?:cuesta|vale|sale)\b|\ben\s+que\s+sucursal(?:es)?\b/', $norm)
        )) {
            return true;
        }

        if (array_intersect($intents, ['direccion', 'horario', 'abierta', 'sucursales', 'cercana', 'promociones', 'pagos', 'delivery'])) {
            // If delivery order (no branch yet) and customer writes a street without asking a question about branches/farmacia, let staff read it.
            if ($case->agencia_id === null && $intents === ['direccion']
                && !preg_match('/\b(sucur[sz]al\w*|farmacia\w*|donde\s+queda\w*|donde\s+estan|ubicacion\s+de|direccion\s+de)\b/', $norm)) {
                return false;
            }
            return true;
        }

        if (array_intersect($intents, ['producto', 'disponibilidad', 'precio'])) {
            return $catalog->search($rawMessage)->isNotEmpty();
        }

        // Also allow direct OTC product name query without explicit verb (e.g. "Ensure Advance chocolate") when catalog matches cleanly
        if ($intents === ['desconocida'] && mb_strlen($norm) >= 4 && $catalog->search($rawMessage)->isNotEmpty()) {
            return true;
        }

        return false;
    }

    private function detectOrder(string $text): ?array
    {
        $digits = null;
        $rawCode = null;

        if (preg_match('/\b(PEDIDO(?:WEB|APP)?[_ -]*N[º°o]?\s*(\d+))\b/iu', $text, $m)) {
            $rawCode = trim($m[1]);
            $digits = $m[2];
        } elseif (preg_match('/🧾\s*\*?Pedido\s+([A-Z0-9_º°-]+)\s*(?:[—-]|Farmacias|\*)/iu', $text, $m)) {
            $rawCode = trim($m[1]);
        } elseif (
            preg_match('/(?:^\s*\*?PEDIDO\s+WEB\s*:\s*([^\r\n*]+)|📦\s*\*?Pedido:\*?\s*([^\r\n]+))/imu', $text, $m)
            && preg_match('/(?:Sucursal|Entrega\s*:|PRODUCTOS|RESUMEN\s+DEL\s+PEDIDO|TOTAL\s*:\s*Bs)/iu', $text)
        ) {
            $candidate = trim((string) (($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '')));
            if ($candidate !== '' && !preg_match('/sin\s+(?:n[uú]mero|id)/iu', $candidate)) {
                $rawCode = $candidate;
            }
        } else {
            return null;
        }

        $order = null;
        $canonicalCode = $digits !== null ? ('PEDIDOWEB_Nº' . $digits) : $rawCode;
        if ($digits !== null) {
            $order = Order::with('items')
                ->where(function ($q) use ($canonicalCode, $rawCode) {
                    $q->where('order_number', $canonicalCode);
                    if ($rawCode !== null && $rawCode !== $canonicalCode) {
                        $q->orWhere('order_number', $rawCode);
                    }
                })
                ->first();
            if (!$order) {
                $byId = Order::with('items')->find((int) $digits);
                if ($byId && $byId->order_number === $canonicalCode) {
                    $order = $byId;
                }
            }
        } elseif ($rawCode !== null && $rawCode !== '') {
            $order = Order::with('items')->where('order_number', $rawCode)->first();
        }

        $activeBranches = $this->directory->active();
        $metaBranchId = (int) ($order?->meta['sucursal_id'] ?? 0);
        $metaBranchName = trim((string) ($order?->meta['sucursal_nombre'] ?? ''));
        $textBranchName = $this->extractBranchLine($text);

        $isDelivery = (bool) (
            preg_match('/Env[ií]o\s+a\s+domicilio/iu', $metaBranchName)
            || preg_match('/Entrega\s*:\s*Env[ií]o\s+a\s+domicilio/iu', $text)
        );

        $branch = null;
        if ($metaBranchId > 0) {
            $branch = $activeBranches->firstWhere('id', $metaBranchId);
        }
        if (!$branch && $metaBranchName !== '' && !preg_match('/Env[ií]o\s+a\s+domicilio/iu', $metaBranchName)) {
            $branch = $this->resolveBranch($metaBranchName, $activeBranches);
        }
        if (!$branch && $textBranchName !== null && !preg_match('/Env[ií]o\s+a\s+domicilio/iu', $textBranchName)) {
            $branch = $this->resolveBranch($textBranchName, $activeBranches);
        }
        if ($branch) {
            $isDelivery = false;
        }

        $displayCode = $order?->order_number ?: ($canonicalCode ?: null);
        $totalFormatted = $order !== null
            ? number_format((float) $order->total, 2, '.', '')
            : $this->extractTotalFromText($text);

        $detailLines = [];
        if ($displayCode !== null && $displayCode !== '') {
            $detailLines[] = "• Código de registro: *{$displayCode}*";
        }
        $branchLabel = $branch ? WhatsAppBranchDirectory::proseName($branch) : null;
        if ($branch) {
            $detailLines[] = "• Sucursal asignada: *{$branchLabel}*";
            $address = trim((string) $branch->direccion);
            if ($address !== '') {
                $detailLines[] = "• Dirección: {$address}";
            }
            if ($schedule = $this->directory->briefSchedule($branch)) {
                $detailLines[] = "• Horario: {$schedule}";
            }
            if ($mapUrl = $this->directory->mapUrl($branch)) {
                $detailLines[] = "• Ubicación GPS: {$mapUrl}";
            }
        } elseif ($isDelivery) {
            $detailLines[] = '• Modalidad: *Envío a domicilio (pendiente de designación de sucursal)*';
        } else {
            $detailLines[] = '• Destino: *Central de atención (pendiente de designación de sucursal)*';
        }
        if ($totalFormatted !== null) {
            $detailLines[] = "• Importe total registrado: *Bs {$totalFormatted}*";
        }

        $codePhrase = $displayCode ? " *{$displayCode}*" : '';
        if ($branch) {
            $reply = "Estimado(a) cliente, le informamos que hemos recepcionado satisfactoriamente su solicitud de pedido{$codePhrase} en *Farmacias Santidad Divina*.\n\n"
                . "📋 *Detalle de recepción:*\n"
                . implode("\n", $detailLines) . "\n\n"
                . "Su requerimiento ha sido derivado a la bandeja de atención de la sucursal *{$branchLabel}*. En breve, nuestro personal verificará la disponibilidad física en sala y se comunicará con usted por este medio para confirmar su pedido y coordinar la entrega.";
            if ($closedNote = $this->closedBranchScheduleNote($branch, $activeBranches)) {
                $reply .= "\n\n" . $closedNote;
            }
            $reason = $displayCode
                ? "Pedido {$displayCode} recepcionado en {$branchLabel}"
                : "Pedido recepcionado en {$branchLabel}";
        } else {
            $reply = "Estimado(a) cliente, le informamos que hemos recepcionado satisfactoriamente su solicitud de pedido{$codePhrase} en *Farmacias Santidad Divina*.\n\n"
                . "📋 *Detalle de recepción:*\n"
                . implode("\n", $detailLines) . "\n\n"
                . ($isDelivery
                    ? 'Su solicitud ha sido registrada en nuestra central de administración. Por favor, indíquenos su dirección exacta o comparta su ubicación GPS por este medio; nuestro equipo designará la sucursal correspondiente y el personal encargado continuará su atención a la brevedad.'
                    : 'Su solicitud ha sido registrada en nuestra central de administración para su designación a sucursal; en breve nuestro personal se comunicará con usted por este medio.');
            $reason = $displayCode
                ? "Pedido {$displayCode} pendiente de designación de sucursal"
                : 'Pedido pendiente de designación de sucursal';
        }

        return [
            'kind' => 'order',
            'order_id' => $order?->id,
            'order_number' => $displayCode,
            'customer_name' => $order?->customer_name,
            'branch_id' => $branch ? (int) $branch->id : null,
            'branch_name' => $branchLabel,
            'is_delivery' => $isDelivery,
            'reason' => $reason,
            'reply' => $reply,
        ];
    }

    private function detectBranchConsultation(string $text): ?array
    {
        if (!preg_match(
            '/\b(?:deseo\s+realizar\s+una\s+consulta|tengo\s+una\s+consulta|quisiera\s+realizar\s+una\s+consulta|quisiera\s+consultar)\s+(?:en|para|sobre|a)\s+la\s+sucursal\s+\*?([^\r\n:*]+)\*?(?:\s*:\s*(.*))?$/isu',
            $text,
            $m
        )) {
            return null;
        }

        $requestedBranch = trim($m[1]);
        $extraQuestion = trim((string) ($m[2] ?? ''));
        $activeBranches = $this->directory->active();
        $branch = $this->resolveBranch($requestedBranch, $activeBranches);

        if (!$branch) {
            return [
                'kind' => 'branch_consultation',
                'order_id' => null,
                'order_number' => null,
                'customer_name' => null,
                'branch_id' => null,
                'branch_name' => null,
                'is_delivery' => false,
                'reason' => 'Consulta general pendiente de designación de sucursal',
                'reply' => "Estimado(a) cliente, hemos recepcionado su solicitud de consulta en *Farmacias Santidad Divina*.\n\nSu mensaje ha sido registrado en nuestra central de administración para designar la sucursal correspondiente; en breve nuestro personal continuará su atención por este medio.",
            ];
        }

        $branchLabel = WhatsAppBranchDirectory::proseName($branch);
        $followUp = $extraQuestion !== ''
            ? "Su requerimiento ya fue derivado a la bandeja de atención de dicha sucursal; en breve nuestro personal revisará su mensaje y le responderá personalmente por este medio."
            : "Por favor, detállenos su consulta o requerimiento a continuación; su conversación ya fue asignada a la bandeja de atención de dicha sucursal y nuestro personal le responderá a la brevedad.";

        $reply = "Estimado(a) cliente, confirmamos la recepción de su solicitud de atención dirigida a la sucursal *{$branchLabel}* de *Farmacias Santidad Divina*.\n\n{$followUp}";
        if ($closedNote = $this->closedBranchScheduleNote($branch, $activeBranches)) {
            $reply .= "\n\n" . $closedNote;
        }

        return [
            'kind' => 'branch_consultation',
            'order_id' => null,
            'order_number' => null,
            'customer_name' => null,
            'branch_id' => (int) $branch->id,
            'branch_name' => $branchLabel,
            'is_delivery' => false,
            'reason' => "Consulta dirigida a sucursal {$branchLabel}",
            'reply' => $reply,
        ];
    }

    private function resolveBranch(string $rawName, Collection $activeBranches): ?Agencia
    {
        $normalizedTarget = $this->language->normalize($rawName);
        if ($normalizedTarget === '') {
            return null;
        }

        $exactByName = $activeBranches->first(
            fn (Agencia $b) => $this->language->normalize((string) $b->nombre) === $normalizedTarget
        );
        if ($exactByName) {
            return $exactByName;
        }

        $exactMatch = $this->directory->match($normalizedTarget, $activeBranches, false);
        if ($exactMatch->count() === 1) {
            return $exactMatch->first();
        }

        $fuzzyMatch = $this->directory->match($normalizedTarget, $activeBranches, true);
        if ($fuzzyMatch->count() === 1) {
            return $fuzzyMatch->first();
        }

        return null;
    }

    private function extractBranchLine(string $text): ?string
    {
        if (preg_match('/(?:📍\s*)?\*?Sucursal(?:\s+seleccionada)?\*?\s*:\s*\*?([^\r\n*]+)\*?/iu', $text, $m)) {
            $val = trim($m[1]);
            return $val !== '' ? $val : null;
        }

        return null;
    }

    private function extractTotalFromText(string $text): ?string
    {
        if (preg_match('/\*?TOTAL\s*:\s*Bs\.?\s*(\d+(?:[.,]\d{1,2})?)\*?/iu', $text, $m)) {
            return number_format((float) str_replace(',', '.', $m[1]), 2, '.', '');
        }

        return null;
    }

    private function closedBranchScheduleNote(Agencia $branch, Collection $activeBranches): ?string
    {
        $now = CarbonImmutable::now(WhatsAppBranchDirectory::ZONE);
        $windows = $this->directory->scheduled($branch, $now);
        if ($windows === null || $this->directory->isWithinHours($windows, $now->format('H:i'))) {
            return null;
        }

        $open24h = $activeBranches->first(function (Agencia $candidate) use ($now) {
            $w = $this->directory->scheduled($candidate, $now);
            if ($w === null) {
                return (bool) preg_match('/\b24\s*(?:horas?|hrs?|h)\b/i', (string) $candidate->horario);
            }
            return $this->directory->isWithinHours($w, $now->format('H:i'));
        });

        $alt = $open24h && (int) $open24h->id !== (int) $branch->id
            ? ' (en este momento se encuentra en atención *' . WhatsAppBranchDirectory::proseName($open24h) . '*)'
            : '';

        return '⏰ *Nota de horario:* Actualmente la sucursal *' . WhatsAppBranchDirectory::proseName($branch) . "* se encuentra fuera de su horario habitual de atención, por lo que su personal procesará este mensaje al iniciar su turno{$alt}.";
    }
}
