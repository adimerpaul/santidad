<?php

namespace App\Services;

use Illuminate\Support\Str;

class WhatsAppAiDraft
{
    // Preserved for legacy bracket-reference drafts and backward-compatible tests.
    public const PHRASES = [
        '¡Hola!', '¡Hola! 😊', '¡Buenas!', '¡Buenas! 😊', 'Claro, te cuento.', 'Con gusto.',
        'Te comparto la información:', 'Esto es lo que pude verificar:', 'Sobre tu consulta:',
        'Estos son los datos:', 'Aquí tienes los detalles:', 'Puedes decirme qué necesitas.',
        '¿En qué puedo ayudarte?', 'Estoy aquí para ayudarte.', 'Gracias por escribirnos.',
        'Espero que te sirva.', '¡Que tengas un buen día!',
    ];

    public static function facts(?array $plan): array
    {
        if (!$plan || ($plan['indicator'] ?? null) === 'human' || !empty($plan['reply'][2])) {
            return [];
        }
        if (isset($plan['ai_facts'])) {
            return $plan['ai_facts'];
        }
        if (!empty($plan['reply'][3])) {
            return [];
        }
        $text = $plan['reply'][0];
        if (mb_strlen($text) > 1200) {
            return [];
        }

        return ['detalle' => $text];
    }

    /**
     * Validates a natural AI-written prose reply against deterministic grounding constraints,
     * or renders a legacy [reference] draft when bracket syntax is used.
     *
     * @return array{ok: bool, text: ?string, reason: ?string}
     */
    public static function evaluate(?array $plan, ?string $draft, ?array $grounding = null): array
    {
        if (!$plan || ($plan['indicator'] ?? null) === 'human') {
            return ['ok' => false, 'text' => null, 'reason' => 'handoff_policy'];
        }
        if (!empty($plan['skip_ai_rewrite']) || (!empty($plan['reply'][2]) && empty($plan['preserve_interactive']))) {
            return ['ok' => false, 'text' => null, 'reason' => 'interactive_template'];
        }
        if ($draft === null || trim($draft) === '') {
            return ['ok' => false, 'text' => null, 'reason' => 'draft_unavailable'];
        }

        $trimmed = self::normalizeWhatsAppFormatting($draft);

        // Legacy [key] bracket format support
        if (preg_match('/^\[[a-z_]{1,24}\]$/m', $trimmed)) {
            $legacy = self::renderLegacyBrackets($plan, $trimmed);
            return $legacy !== null
                ? ['ok' => true, 'text' => $legacy, 'reason' => null]
                : ['ok' => false, 'text' => null, 'reason' => 'invalid_draft'];
        }

        if ($grounding === null) {
            // Without explicit grounding metadata, only legacy bracket references are accepted.
            return ['ok' => false, 'text' => null, 'reason' => 'invalid_draft'];
        }

        return self::validateProse($trimmed, $grounding);
    }

    /**
     * Deterministic fact & safety validator for free-form natural AI prose.
     *
     * @return array{ok: bool, text: ?string, reason: ?string}
     */
    public static function validateProse(string $draft, array $grounding): array
    {
        $draft = self::normalizeWhatsAppFormatting($draft);
        if ($draft === '' || mb_strlen($draft) > 1800) {
            return ['ok' => false, 'text' => null, 'reason' => 'malformed_draft'];
        }
        if (preg_match('/^\s*[\[{]|```|<\/?[a-z_]+>|\[(?:clave|detalle|dato_privado|correo|enlace|[a-z_]{2,24})\]/iu', $draft)) {
            return ['ok' => false, 'text' => null, 'reason' => 'malformed_draft'];
        }

        $ascii = Str::lower(Str::ascii($draft));

        // 0. Off-topic hallucinations & missing concrete product/currency/branch details
        if (preg_match('/\b(asistente virtual|soy un bot|soy una ia)\b/', $ascii)) {
            return ['ok' => false, 'text' => null, 'reason' => 'banned_bot_phrase'];
        }
        if (($grounding['requires_product_mention'] ?? false) && !empty($grounding['product_tokens'])) {
            if (empty($grounding['price_allowed'])
                && preg_match('/\b(?:desea[rs]?|quieres?|gustaria|interesa)\b[^.!?\n]*\b(?:precio|costo)\b/', $ascii)) {
                return ['ok' => false, 'text' => null, 'reason' => 'banned_bot_phrase'];
            }
            $mentionsProduct = false;
            foreach ($grounding['product_tokens'] as $pt) {
                if ($pt !== '' && str_contains($ascii, (string) $pt)) {
                    $mentionsProduct = true;
                    break;
                }
            }
            if (!$mentionsProduct) {
                return ['ok' => false, 'text' => null, 'reason' => 'missing_product_detail'];
            }
        }
        if ($grounding['requires_price_bs'] ?? false) {
            $hasBsPrice = preg_match_all('/(?:\bbs\.?\s*(\d{1,5}(?:[.,]\d{1,2})?)|(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\.?\b|bolivianos?\b))/iu', $draft, $reqPrices);
            if ((empty($grounding['prices']) && !preg_match('/\b(bs\.?|bolivianos?)\b/i', $ascii))
                || (!empty($grounding['prices']) && !$hasBsPrice)
                || preg_match('/\b(confirm(?:a|ar|aras|arias|es)\s+si\s+est[ao]s\s+interesad|te\s+proporcionaremos\s+el\s+precio)\b/', $ascii)) {
                return ['ok' => false, 'text' => null, 'reason' => 'missing_price_or_currency'];
            }
        }
        if (!empty($grounding['stock_branch_tokens']) && count($grounding['stock_branch_tokens']) >= 2) {
            $matchedCount = 0;
            foreach ($grounding['stock_branch_tokens'] as $st) {
                if ($st !== '' && str_contains($ascii, (string) $st)) {
                    $matchedCount++;
                }
            }
            if ($matchedCount < min(2, count($grounding['stock_branch_tokens']))) {
                return ['ok' => false, 'text' => null, 'reason' => 'missing_branch_detail'];
            }
        }
        if (array_key_exists('queried_promotions', $grounding) && !$grounding['queried_promotions']) {
            if (preg_match('/\b(no\s+(?:tenemos|hay|contamos\s+con)\s+promociones|sin\s+promociones\s+(?:generales|registradas|vigentes))\b/', $ascii)) {
                return ['ok' => false, 'text' => null, 'reason' => 'off_topic_reply'];
            }
        }
        if (array_key_exists('checked_open', $grounding) && !$grounding['checked_open']) {
            if (preg_match('/\b(estamos\s+abiert[ao]s?(?:\s+ahora)?|si\s+atendemos\s+ahora)\b/', $ascii)) {
                return ['ok' => false, 'text' => null, 'reason' => 'off_topic_reply'];
            }
        }
        if (($grounding['requires_branch_mention'] ?? false) && !empty($grounding['branch_tokens'])) {
            $mentionsBranch = false;
            foreach ($grounding['branch_tokens'] as $tok) {
                if ($tok !== '' && str_contains($ascii, (string) $tok)) {
                    $mentionsBranch = true;
                    break;
                }
            }
            if (!$mentionsBranch) {
                return ['ok' => false, 'text' => null, 'reason' => 'missing_branch_detail'];
            }
        }
        foreach ($grounding['forbidden_branch_tokens'] ?? [] as $forbiddenTok) {
            $ft = (string) $forbiddenTok;
            if ($ft !== '' && preg_match('/\b' . preg_quote($ft, '/') . '\b/', $ascii)) {
                return ['ok' => false, 'text' => null, 'reason' => 'off_topic_reply'];
            }
        }
        if (($grounding['forbid_branch_names'] ?? false)
            && preg_match('/\b(?:farmacias?\s+(?!santidad\s+divina\b)[a-z]+|santidad\s+divina\s*(?:-|i|ii|iii|iv\b))/i', $ascii)) {
            return ['ok' => false, 'text' => null, 'reason' => 'off_topic_reply'];
        }
        if (($grounding['must_mention_hours'] ?? false) && !preg_match('/\b(\d{1,2}:\d{2}|24\s*(?:horas?|hrs?|h))\b/i', $ascii)) {
            return ['ok' => false, 'text' => null, 'reason' => 'missing_schedule_hours'];
        }
        if (($grounding['queried_specific_moment'] ?? false)
            && preg_match('/\ben\s+este\s+momento\s*(?:\(|[^.\n]{0,45}\b(?:estamos|estan|nuestras?\s+sucursales?|atiend))/i', $ascii)) {
            return ['ok' => false, 'text' => null, 'reason' => 'contradicts_open_status'];
        }
        if (($grounding['checked_open'] ?? false) && array_key_exists('all_branches_24h', $grounding) && !$grounding['all_branches_24h']
            && (preg_match('/\b(todas?\s+(?:las?\s+|nuestras?\s+)?(?:farmacias?|sucursales?|establecimientos?)\s+(?:estan\s+|atienden\s+)?(?:abiert[ao]s?\s+)?(?:las?\s+|hasta\s+las?\s+)24\s*(?:horas?|hrs?|h)|todas\s+son\s+24\s*horas)\b/', $ascii)
                || preg_match('/\btodas?\b[^.\n]{0,60}\b(?:abiert[ao]s?|atienden|funcionan|son)\b[^.\n]{0,30}\b(?:las?\s+|hasta\s+las?\s+)24\s*(?:horas?|hrs?|h)\b/', $ascii))) {
            return ['ok' => false, 'text' => null, 'reason' => 'contradicts_schedule_scope'];
        }

        // 1. Clinical / dosage / medication recommendation prohibition
        if (preg_match('/\b(toma(?:r)?\s+cada\s+\d+|dosis\s+recomendad|te\s+recomiendo\s+tomar|sirve\s+para|alivi(?:a|an|ar)\b|indicad[oa]\s+para|para\s+(?:la\s+|el\s+|los\s+)?(?:gripe|resfri\w*|fiebre|tos|dolor\w*|congestion|sintomas?)|antibiotic[oa]s?|psicotropic[oa]s?|estupefacientes?|automedic\w*)\b/', $ascii)) {
            return ['ok' => false, 'text' => null, 'reason' => 'unauthorized_medical_claim'];
        }

        // 2. Order confirmation or stock reservation commitment prohibition
        if (preg_match('/\b(queda\s+reservad[oa]|te\s+lo\s+reserv(?:o|amos)|tu\s+pedido\s+(?:ya\s+)?(?:esta|quedo)\s+confirmad[oa]|compra\s+confirmada|ya\s+va\s+en\s+camino)\b/', $ascii)) {
            return ['ok' => false, 'text' => null, 'reason' => 'unauthorized_commitment'];
        }

        // 3. Unauthorized URLs or phone numbers
        $allowedUrls = array_map('strval', $grounding['urls'] ?? []);
        if (preg_match_all('#https?://[^\s)\]>]+#iu', $draft, $urlMatches)) {
            foreach ($urlMatches[0] as $url) {
                $cleanUrl = rtrim($url, '.,;');
                if (!in_array($cleanUrl, $allowedUrls, true)) {
                    return ['ok' => false, 'text' => null, 'reason' => 'unauthorized_contact_or_url'];
                }
            }
        }
        $allowedPhones = array_map(fn ($p) => preg_replace('/\D/', '', (string) $p), $grounding['phones'] ?? []);
        $draftWithoutUrls = preg_replace('#https?://\S+#iu', '', $draft);
        if (preg_match_all('/(?<!\d)(?!\d{4}-\d{1,2}-\d{1,2}\b)(?:\+?\d[\d\s-]{5,14}\d)(?!\d)/u', (string) $draftWithoutUrls, $phoneMatches)) {
            foreach ($phoneMatches[0] as $rawPhone) {
                $digits = preg_replace('/\D/', '', $rawPhone);
                if (strlen($digits) >= 7 && !in_array($digits, $allowedPhones, true)) {
                    return ['ok' => false, 'text' => null, 'reason' => 'unauthorized_contact_or_url'];
                }
            }
        }

        // 4. Price grounding check (Bs / bolivianos)
        $allowedPrices = array_map('floatval', $grounding['prices'] ?? []);
        $priceAllowed = (bool) ($grounding['price_allowed'] ?? !empty($allowedPrices));
        if (preg_match_all('/(?:\bbs\.?\s*(\d{1,5}(?:[.,]\d{1,2})?)|(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\.?\b|bolivianos?\b))/iu', $draft, $priceMatches, PREG_SET_ORDER)) {
            if (!$priceAllowed || !$allowedPrices) {
                return ['ok' => false, 'text' => null, 'reason' => 'invented_price_or_number'];
            }
            foreach ($priceMatches as $m) {
                $rawNum = $m[1] !== '' ? $m[1] : $m[2];
                $val = round((float) str_replace(',', '.', $rawNum), 2);
                $matched = false;
                foreach ($allowedPrices as $allowed) {
                    if (abs($allowed - $val) < 0.02) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return ['ok' => false, 'text' => null, 'reason' => 'invented_price_or_number'];
                }
            }
        }

        // 5. Discount percentage grounding check
        $allowedPcts = array_map('floatval', $grounding['percentages'] ?? []);
        if (preg_match_all('/(\d{1,3}(?:[.,]\d{1,2})?)\s*(?:%|por\s+ciento\b)/iu', $draft, $pctMatches)) {
            foreach ($pctMatches[1] as $rawPct) {
                $pct = round((float) str_replace(',', '.', $rawPct), 2);
                $matched = false;
                foreach ($allowedPcts as $allowed) {
                    if (abs($allowed - $pct) < 0.02) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    return ['ok' => false, 'text' => null, 'reason' => 'invented_discount'];
                }
            }
        }

        // 6. Schedule / clock time grounding check
        $allowedHours = array_map('intval', $grounding['hours'] ?? []);
        $exactTimes = array_map('strval', $grounding['exact_times'] ?? []);
        $foundHours = [];
        if (preg_match_all('/\b([01]?\d|2[0-4]):([0-5]\d)\b/u', $draft, $hmMatches, PREG_SET_ORDER)) {
            foreach ($hmMatches as $hm) {
                $h = (int) $hm[1];
                $min = $hm[2];
                $foundHours[] = $h;
                if ($min !== '00' && $exactTimes) {
                    $normHm = sprintf('%02d:%s', $h, $min);
                    $normHm12 = sprintf('%02d:%s', $h % 12 === 0 ? 12 : $h % 12, $min);
                    $normHm24 = sprintf('%02d:%s', ($h % 12) + 12, $min);
                    if (!in_array($normHm, $exactTimes, true) && !in_array($normHm12, $exactTimes, true) && !in_array($normHm24, $exactTimes, true)) {
                        return ['ok' => false, 'text' => null, 'reason' => 'invented_schedule_time'];
                    }
                }
            }
        }
        if (preg_match_all('/(?:(?<!:)\b(\d{1,2})|\b(\d{1,2}):[0-5]\d)\s*(?:a\.?\s*m\.?|p\.?\s*m\.?)\b/iu', $draft, $ampmMatches, PREG_SET_ORDER)) {
            foreach ($ampmMatches as $am) {
                $foundHours[] = (int) ($am[1] !== '' ? $am[1] : $am[2]);
            }
        }
        if (preg_match_all('/\b(?:a\s+las|desde\s+las|hasta\s+las)\s+(\d{1,2})(?!\s*(?:[:\d]|sucursales\b|farmacias\b|agencias\b|opciones\b|presentaciones\b|unidades\b|cajas\b))/iu', $draft, $atHourMatches)) {
            foreach ($atHourMatches[1] as $h) {
                $foundHours[] = (int) $h;
            }
        }
        if ($foundHours) {
            if (!$allowedHours) {
                return ['ok' => false, 'text' => null, 'reason' => 'invented_schedule_time'];
            }
            foreach ($foundHours as $h) {
                if (!in_array($h, $allowedHours, true)) {
                    return ['ok' => false, 'text' => null, 'reason' => 'invented_schedule_time'];
                }
            }
        }

        // 7. Open / Closed truthfulness check
        if (($grounding['checked_open'] ?? false) && !($grounding['any_open'] ?? false)) {
            if (preg_match_all('/\b(esta(?:mos|n)?\s+(?:abiert[ao]s?|atendiendo)|se\s+encuentran?\s+abiert[ao]s?|si\s+atiend(?:e|en)\s+(?:ahora|ahorita|a\s+esa\s+hora))\b/', $ascii, $openClaims, PREG_OFFSET_CAPTURE)) {
                foreach ($openClaims[0] as [, $offset]) {
                    $prefix = substr($ascii, max(0, $offset - 80), min(80, $offset));
                    if (!preg_match('/\b(no|ni|tampoco|sin|(?:saber|confirmar\w*|asegurar\w*|decir\w*|indicar\w*|verificar\w*|garantizar\w*|pregunt\w*|certeza\s+de)\s+si)\b/', $prefix)) {
                        return ['ok' => false, 'text' => null, 'reason' => 'contradicts_open_status'];
                    }
                }
            }
        }

        // 8. Stock truthfulness check
        if (($grounding['checked_stock'] ?? false) && !($grounding['any_stock'] ?? false)) {
            if (preg_match_all('/\b(si\s*,?\s*tenemos|si\s*,?\s*contamos\s+con|tenemos\s+(?:en\s+)?stock|tenemos\s+disponible|contamos\s+con\s+(?:stock|disponibilidad|unidades)|hay\s+(?:en\s+)?stock)\b/', $ascii, $stockClaims, PREG_OFFSET_CAPTURE)) {
                foreach ($stockClaims[0] as [, $offset]) {
                    $prefix = substr($ascii, max(0, $offset - 80), min(80, $offset));
                    if (!preg_match('/\b(no|ni|tampoco|sin|(?:saber|confirmar\w*|asegurar\w*|decir\w*|indicar\w*|verificar\w*)\s+si)\b/', $prefix)) {
                        return ['ok' => false, 'text' => null, 'reason' => 'contradicts_stock_status'];
                    }
                }
            }
        }

        return ['ok' => true, 'text' => $draft, 'reason' => null];
    }

    public static function render(?array $plan, ?string $draft, ?array $grounding = null): ?string
    {
        return self::evaluate($plan, $draft, $grounding)['text'];
    }

    public static function apply(?array $plan, ?string $draft, bool $interpreted = false, ?array $grounding = null): ?array
    {
        $evaluation = self::evaluate($plan, $draft, $grounding);
        if (!$evaluation['ok'] || $evaluation['text'] === null) {
            if ($interpreted && !empty($plan['compact_fallback'])) {
                $plan['reply'] = [implode("\n", self::facts($plan)), $plan['reply'][1]];
                $plan['context'] = $plan['ai_context'] ?? $plan['context'];
                $plan['introduce'] = false;
            }
            return $plan;
        }
        $interactive = $plan['reply'][2] ?? null;
        if (is_array($interactive) && isset($interactive['body']['text'])) {
            $interactive['body']['text'] = mb_substr($evaluation['text'], 0, 1024);
        }
        $plan['reply'] = [$evaluation['text'], $plan['reply'][1], $interactive, $plan['reply'][3] ?? []];
        $plan['introduce'] = false;
        $plan['context'] = $plan['ai_context'] ?? $plan['context'];
        $plan['ai_written'] = true;

        return $plan;
    }

    private static function renderLegacyBrackets(?array $plan, string $draft): ?string
    {
        $facts = self::facts($plan);
        if (!$facts || strlen($draft) > 1000) {
            return null;
        }
        $lines = preg_split('/\R/', trim($draft), -1, PREG_SPLIT_NO_EMPTY);
        if (count($lines) > count($facts) + 3) {
            return null;
        }
        $used = [];
        $prose = [];
        $rendered = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (preg_match('/^\[([a-z_]{1,24})\]$/D', $line, $match)) {
                $key = $match[1];
                if (!isset($facts[$key]) || isset($used[$key])) {
                    return null;
                }
                $used[$key] = true;
                $rendered[] = str_replace('*', '', $facts[$key]);
                continue;
            }
            if (!in_array($line, self::PHRASES, true) || isset($prose[$line])) {
                return null;
            }
            $prose[$line] = true;
            $rendered[] = $line;
        }

        return count($used) === count($facts) ? implode("\n", $rendered) : null;
    }

    public static function normalizeWhatsAppFormatting(string $draft): string
    {
        $trimmed = trim($draft);
        if (mb_strlen($trimmed) >= 4 && str_starts_with($trimmed, '"') && str_ends_with($trimmed, '"')) {
            $trimmed = trim(mb_substr($trimmed, 1, -1));
        }
        // Convert Markdown [Label](https://...) links to bare URLs so WhatsApp renders clickable previews cleanly
        $trimmed = (string) preg_replace('/\[([^\]\n]{1,80})\]\((https?:\/\/[^\s)]+)\)/iu', '$2', $trimmed);
        // Convert Markdown **bold** / ***bold*** to WhatsApp single-asterisk *bold*
        $trimmed = (string) preg_replace('/\*{2,3}([^*\n]+?)\*{2,3}/u', '*$1*', $trimmed);
        // Convert Markdown headings (### Title) to WhatsApp *Title*
        $trimmed = (string) preg_replace('/^[ \t]*#{1,4}[ \t]+(.+?)[ \t]*$/mu', '*$1*', $trimmed);

        return trim($trimmed);
    }
}
