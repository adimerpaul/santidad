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
        $case->whatsapp_context = null;
        $case->whatsapp_context_expires_at = null;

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

    public function buildBotPlan(array $intake): array
    {
        return [
            'reply' => [$intake['reply'], null],
            'introduce' => false,
            'context' => [],
            'indicator' => 'human',
            'reason' => $intake['reason'] ?? 'Solicitud derivada al personal',
            'branch' => $intake['branch_id'] ?? null,
        ];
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
        if ($branch) {
            $detailLines[] = "• Sucursal asignada: *{$branch->nombre}*";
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
                . "Su requerimiento ha sido derivado a la bandeja de atención de la sucursal *{$branch->nombre}*. En breve, nuestro personal verificará la disponibilidad física en sala y se comunicará con usted por este medio para confirmar su pedido y coordinar la entrega.";
            if ($closedNote = $this->closedBranchScheduleNote($branch, $activeBranches)) {
                $reply .= "\n\n" . $closedNote;
            }
            $reason = $displayCode
                ? "Pedido {$displayCode} recepcionado en {$branch->nombre}"
                : "Pedido recepcionado en {$branch->nombre}";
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
            'branch_name' => $branch?->nombre,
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

        $followUp = $extraQuestion !== ''
            ? "Su requerimiento ya fue derivado a la bandeja de atención de dicha sucursal; en breve nuestro personal revisará su mensaje y le responderá personalmente por este medio."
            : "Por favor, detállenos su consulta o requerimiento a continuación; su conversación ya fue asignada a la bandeja de atención de dicha sucursal y nuestro personal le responderá a la brevedad.";

        $reply = "Estimado(a) cliente, confirmamos la recepción de su solicitud de atención dirigida a la sucursal *{$branch->nombre}* de *Farmacias Santidad Divina*.\n\n{$followUp}";
        if ($closedNote = $this->closedBranchScheduleNote($branch, $activeBranches)) {
            $reply .= "\n\n" . $closedNote;
        }

        return [
            'kind' => 'branch_consultation',
            'order_id' => null,
            'order_number' => null,
            'customer_name' => null,
            'branch_id' => (int) $branch->id,
            'branch_name' => $branch->nombre,
            'is_delivery' => false,
            'reason' => "Consulta dirigida a sucursal {$branch->nombre}",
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
            ? " (en este momento se encuentra en atención *{$open24h->nombre}*)"
            : '';

        return "⏰ *Nota de horario:* Actualmente la sucursal *{$branch->nombre}* se encuentra fuera de su horario habitual de atención, por lo que su personal procesará este mensaje al iniciar su turno{$alt}.";
    }
}
