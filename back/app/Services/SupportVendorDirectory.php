<?php

namespace App\Services;

use App\Models\SupportCase;
use App\Models\Vendedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SupportVendorDirectory
{
    public static function hasVendorColumn(): bool
    {
        return Schema::hasTable('support_cases') && Schema::hasColumn('support_cases', 'is_vendor');
    }

    public static function normalizeDigits(?string $phone): string
    {
        return preg_replace('/\D+/', '', (string) $phone) ?? '';
    }

    public static function normalizeLocalPhone(?string $phone): string
    {
        $digits = self::normalizeDigits($phone);
        if (strlen($digits) === 11 && str_starts_with($digits, '591')) {
            return substr($digits, 3);
        }

        return $digits;
    }

    public static function toWhatsAppRecipient(?string $phone): string
    {
        $digits = self::normalizeDigits($phone);
        if (strlen($digits) === 8) {
            return '591' . $digits;
        }

        return $digits;
    }

    public function findByPhone(?string $phone): ?Vendedor
    {
        if (!Schema::hasTable('vendedors')) {
            return null;
        }

        $local = self::normalizeLocalPhone($phone);
        $full = self::toWhatsAppRecipient($phone);
        if (strlen($local) < 7) {
            return null;
        }

        $query = Vendedor::query();
        if (Schema::hasTable('clients')) {
            $query->with('client:id,nombreRazonSocial');
        }

        // Fast exact check for common 8-digit / 591+8-digit storage
        $direct = (clone $query)
            ->whereIn('celular', array_values(array_unique([$local, $full, '+' . $full])))
            ->orderByDesc('activo')
            ->orderByDesc('id')
            ->first();
        if ($direct) {
            return $direct;
        }

        // Fallback for numbers stored with spaces, dashes or parentheses
        return $query
            ->orderByDesc('activo')
            ->orderByDesc('id')
            ->get()
            ->first(fn (Vendedor $v) => self::normalizeLocalPhone($v->celular) === $local);
    }

    public static function isPurchaseOrderMessage(?string $text): bool
    {
        $clean = trim((string) $text);
        if ($clean === '') {
            return false;
        }

        return str_contains($clean, 'Le envío una nueva orden de compra aprobada')
            && str_contains($clean, 'LISTA DE PRODUCTOS');
    }

    public static function extractVendorNameFromOrderText(?string $text): ?string
    {
        if (!is_string($text) || $text === '') {
            return null;
        }

        if (preg_match('/HOLA\s+([^\r\n*]+)\*?/iu', $text, $m)) {
            $name = trim($m[1]);
            return $name !== '' ? mb_substr($name, 0, 160) : null;
        }

        return null;
    }

    public function syncVendorCases(Vendedor $vendedor): void
    {
        if (!self::hasVendorColumn()) {
            return;
        }

        $recipient = self::toWhatsAppRecipient($vendedor->celular);
        if ($recipient === '') {
            return;
        }

        $threadKeys = [];
        $configuredPhoneId = trim((string) config('services.whatsapp_webhook.test_phone_number_id'));
        if ($configuredPhoneId !== '') {
            $threadKeys[] = hash('sha256', $configuredPhoneId . ':' . $recipient);
        }
        if (Schema::hasTable('whatsapp_test_events')) {
            foreach (DB::table('whatsapp_test_events')->distinct()->pluck('phone_number_id') as $phoneId) {
                $phoneId = trim((string) $phoneId);
                if ($phoneId !== '') {
                    $threadKeys[] = hash('sha256', $phoneId . ':' . $recipient);
                }
            }
        }
        $threadKeys = array_values(array_unique($threadKeys));

        $cases = SupportCase::query()
            ->where(function ($q) use ($vendedor, $threadKeys) {
                $q->where('vendedor_id', $vendedor->id);
                if ($threadKeys !== []) {
                    $q->orWhereIn('whatsapp_thread_key', $threadKeys);
                }
            })
            ->get();

        foreach ($cases as $case) {
            $this->markCaseAsVendor($case, $vendedor, $recipient);
        }
    }

    public function backfillExistingCases(): void
    {
        if (!self::hasVendorColumn()) {
            return;
        }

        if (Schema::hasTable('vendedors')) {
            foreach (Vendedor::orderBy('activo')->orderBy('id')->get() as $vendedor) {
                $this->syncVendorCases($vendedor);
            }
        }

        // Also detect any WhatsApp case where a purchase order message was already sent
        if (Schema::hasTable('support_messages')) {
            $orderCaseIds = DB::table('support_messages')
                ->where('text', 'like', '%Le envío una nueva orden de compra aprobada%')
                ->distinct()
                ->pluck('support_case_id');

            foreach (SupportCase::whereIn('id', $orderCaseIds)->get() as $case) {
                $vendor = $case->whatsapp_recipient ? $this->findByPhone($case->whatsapp_recipient) : null;
                $fallbackName = null;
                if (!$vendor && $case->customer_name === 'Contacto de WhatsApp') {
                    $orderText = $case->messages()
                        ->where('text', 'like', '%Le envío una nueva orden de compra aprobada%')
                        ->latest('id')
                        ->value('text');
                    $fallbackName = self::extractVendorNameFromOrderText($orderText);
                }
                $this->markCaseAsVendor($case, $vendor, null, $fallbackName);
            }
        }
    }

    public function markCaseAsVendor(
        SupportCase $case,
        ?Vendedor $vendedor = null,
        ?string $recipient = null,
        ?string $fallbackName = null,
    ): void {
        if (!self::hasVendorColumn()) {
            return;
        }

        $case->is_vendor = true;
        if ($vendedor) {
            $case->vendedor_id = $vendedor->id;
            $cleanName = trim((string) $vendedor->nombre);
            if ($cleanName !== '') {
                $case->customer_name = mb_substr($cleanName, 0, 160);
            }
        } elseif ($fallbackName !== null && $fallbackName !== '' && $case->customer_name === 'Contacto de WhatsApp') {
            $case->customer_name = mb_substr($fallbackName, 0, 160);
        }

        if ($recipient && !$case->whatsapp_recipient) {
            $case->whatsapp_recipient = $recipient;
        }

        $case->agencia_id = null;
        $case->mode = 'manual';
        $case->whatsapp_bot_step = null;
        $case->whatsapp_context = null;
        $case->whatsapp_context_expires_at = null;
        $case->whatsapp_indicator = 'human';
        $case->whatsapp_handoff_reason = 'Conversación con vendedor / proveedor';
        $case->save();
    }
}
