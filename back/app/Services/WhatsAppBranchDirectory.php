<?php

namespace App\Services;

use App\Models\Agencia;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class WhatsAppBranchDirectory
{
    public const ZONE = 'America/La_Paz';
    private const DIRECTORY_MESSAGE_LENGTH = 3500;
    private const DAYS = ['lunes', 'martes', 'miercoles', 'jueves', 'viernes', 'sabado', 'domingo'];
    private ?Collection $activeBranches = null;

    public function __construct(private WhatsAppIntentDetector $language)
    {
    }

    public function active(): Collection
    {
        $load = fn () => self::sortBranches(Agencia::where('status', 'ACTIVO')->orderBy('id')->get());
        return $this->activeBranches ??= app()->environment('testing')
            ? $load()
            : \Illuminate\Support\Facades\Cache::remember('whatsapp-public-branches-v2', 60, $load);
    }

    public static function sortBranches(Collection $branches): Collection
    {
        return $branches->sortBy(fn ($branch) => self::sortKey(
            (string) ($branch->nombre ?? ''),
            (int) ($branch->id ?? 0)
        ))->values();
    }

    public static function sortKey(string $rawName, int $id = 0): string
    {
        $title = mb_strtoupper(self::friendlyTitleFromStrings($rawName, null, 40), 'UTF-8');

        if (preg_match('/^SANTIDAD[\s-]+DIVINA(?:\s+S\.R\.L\.)?\s+(\d+)$/u', $title, $m)) {
            return sprintf('10-%04d-%06d', (int) $m[1], $id);
        }
        if (str_starts_with($title, 'FARMACIA POTOSI')) {
            return sprintf('20-0001-%06d', $id);
        }
        if (preg_match('/^SANTIDAD\s+DIVINA\s+(I|II|III|IV|V|VI|VII|VIII|IX|X)$/u', $title, $m)) {
            $romans = ['I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6, 'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10];
            return sprintf('30-%04d-%06d', $romans[$m[1]] ?? 99, $id);
        }

        return sprintf('90-%06d-%s', $id, $title);
    }

    public static function friendlyTitle(Agencia $branch, int $maxLength = 24): string
    {
        return self::friendlyTitleFromStrings((string) $branch->nombre, $branch->direccion, $maxLength);
    }

    public static function proseName(Agencia $branch): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', (string) $branch->nombre));
        if (preg_match('/^(?:FCIA\.?|FARMACIA)?[\s-]*SANTIDAD[\s-]*DIVINA[\s-]*(?:S\.?R\.?L\.?)?\s*(\d+)\b/iu', $clean, $m)) {
            return 'SANTIDAD-DIVINA S.R.L. ' . $m[1];
        }

        return $clean;
    }

    public static function friendlyTitleFromStrings(string $rawName, ?string $rawAddress = null, int $maxLength = 24): string
    {
        $clean = trim(preg_replace('/\s+/u', ' ', $rawName));
        if ($clean === '') {
            return 'Sucursal';
        }

        $withoutParens = trim((string) preg_replace('/\s*\([^)]*\)/u', '', $clean));
        $base = $withoutParens !== '' ? $withoutParens : $clean;

        if (preg_match('/^(?:FCIA\.?|FARMACIA)?[\s-]*SANTIDAD[\s-]*DIVINA[\s-]*(?:S\.?R\.?L\.?)?\s*(\d+)\b/iu', $base, $m)) {
            return self::truncateWords('SANTIDAD-DIVINA S.R.L. ' . $m[1], $maxLength);
        }

        if (preg_match('/^(?:FCIA\.?|FARMACIA)?[\s-]*SANTIDAD[\s-]*DIVINA\s+(I|II|III|IV|V|VI|VII|VIII|IX|X)\b/iu', $base, $m)) {
            return self::truncateWords('SANTIDAD DIVINA ' . mb_strtoupper($m[1], 'UTF-8'), $maxLength);
        }

        $readable = trim((string) preg_replace('/\b(?:FCIA\.?|S\.?R\.?L\.?)\b/iu', '', $base));
        $readable = trim((string) preg_replace('/\s+/u', ' ', $readable), " \t\n\r\0\x0B-·.");

        return self::truncateWords($readable !== '' ? $readable : $base, $maxLength);
    }

    public static function compactAddress(?string $rawAddress, string $prefix = '📍 ', int $maxLength = 72): string
    {
        $addr = trim(preg_replace('/\s+/u', ' ', (string) $rawAddress));
        if ($addr === '') {
            return mb_substr($prefix . 'Dirección por confirmar', 0, $maxLength);
        }

        $addr = preg_replace('/\bN(?:ro\.?|°|º)\s*/iu', 'Nº ', $addr);
        $addr = trim(preg_replace('/\s+/u', ' ', (string) $addr));
        $candidate = $prefix . $addr;
        if (mb_strlen($candidate) <= $maxLength) {
            return $candidate;
        }

        $shortened = preg_replace(
            ['/\bAvenida\b/iu', '/\bCalle\b/iu', '/\besquina\b/iu', '/\bentre\b/iu', '/\bNº\s+/u'],
            ['Av.', 'C.', 'esq.', 'e/', 'Nº'],
            $addr
        );
        $shortened = trim(preg_replace('/\s+/u', ' ', (string) $shortened));
        if (mb_strlen($prefix . $shortened) <= $maxLength) {
            return $prefix . $shortened;
        }

        return self::truncateWords($prefix . $shortened, $maxLength);
    }

    public static function menuRow(Agencia $branch, string $addressPrefix = '📍 '): array
    {
        return [
            'id' => "support:branch:{$branch->id}",
            'title' => self::friendlyTitle($branch, 24),
            'description' => self::compactAddress($branch->direccion, $addressPrefix, 72),
        ];
    }

    private static function extractMainStreet(?string $rawAddress): string
    {
        $addr = trim((string) $rawAddress);
        if ($addr === '') {
            return '';
        }
        $beforeNumber = preg_split('/\b(?:N(?:ro\.?|°|º)|entre|esq\.?|esquina|#|\d)/iu', $addr, 2)[0] ?? '';
        $beforeNumber = preg_replace('/^\s*(?:Av\.?|Avenida|Calle|C\.|Pasaje|Pje\.?)\s+/iu', '', trim($beforeNumber));
        $clean = trim(preg_replace('/[^\p{L}\s-]+/u', ' ', (string) $beforeNumber));
        $clean = trim(preg_replace('/\s+/u', ' ', $clean));

        return $clean !== '' ? self::titleSpanish($clean) : '';
    }

    private static function titleSpanish(string $value): string
    {
        $lower = mb_convert_case(mb_strtolower($value, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
        $smallWords = ['De', 'Del', 'La', 'Las', 'Los', 'El', 'Y', 'E', 'En', 'Al'];
        $parts = explode(' ', $lower);
        foreach ($parts as $i => $word) {
            if ($i > 0 && in_array($word, $smallWords, true)) {
                $parts[$i] = mb_strtolower($word, 'UTF-8');
            } elseif (preg_match('/^(I|Ii|Iii|Iv|V)$/u', $word)) {
                $parts[$i] = mb_strtoupper($word, 'UTF-8');
            }
        }

        return implode(' ', $parts);
    }

    private static function truncateWords(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }
        $slice = mb_substr($text, 0, $maxLength - 1);
        $lastSpace = mb_strrpos($slice, ' ');
        if ($lastSpace !== false && $lastSpace >= (int) ($maxLength * 0.55)) {
            $slice = rtrim(mb_substr($slice, 0, $lastSpace), ' ·-.,');
        }

        return $slice . '…';
    }

    public function match(string $message, Collection $branches, bool $allowFuzzy = true): Collection
    {
        $text = trim(preg_replace('/\s+/', ' ', str_replace('.', ' ', $this->language->normalize($message))));
        $words = preg_split('/\s+/', $text);
        $exact = $branches->filter(function (Agencia $branch) use ($text) {
            foreach ($this->aliases($branch) as $alias) {
                if (str_contains(" $text ", " $alias ") || (str_contains($alias, ' ') && str_contains(" $text ", ' ' . str_replace(' ', '', $alias) . ' '))) {
                    return true;
                }
            }
            return false;
        });
        if ($exact->isNotEmpty() || !$allowFuzzy) {
            return $exact->values();
        }

        return $branches->filter(function (Agencia $branch) use ($words) {
            foreach ($this->aliases($branch) as $alias) {
                if (strlen($alias) < 4) {
                    continue;
                }
                $size = str_word_count($alias);
                for ($index = 0; $index + $size <= count($words); $index++) {
                    $phrase = implode(' ', array_slice($words, $index, $size));
                    if (strlen($phrase) >= 4 && levenshtein($alias, $phrase) === 1) {
                        return true;
                    }
                }
            }
            return false;
        })->values();
    }

    private function aliases(Agencia $branch): array
    {
        $rawLower = Str::lower(Str::ascii((string) $branch->nombre));
        $parenthetical = [];
        if (preg_match_all('/\(([^)]+)\)/', $rawLower, $parens)) {
            foreach ($parens[1] as $inside) {
                $cleanInside = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9 ]+/', ' ', $inside)));
                if (strlen($cleanInside) >= 3) {
                    $parenthetical[] = $cleanInside;
                    $shortInside = trim(preg_replace('/\s+/', ' ', preg_replace('/\b(de|del|la|el|las|los)\b/', ' ', $cleanInside)));
                    if (strlen($shortInside) >= 3) {
                        $parenthetical[] = $shortInside;
                    }
                }
            }
        }

        $name = str_replace('.', ' ', $this->language->normalize($branch->nombre));
        $commonNames = preg_match('/\bcasa matriz\b/', $name) ? ['central', 'casa matriz'] : [];
        if (preg_match('/\bs\s*r\s*l\s*(\d+)\b/', $name, $numMatch)) {
            $num = $numMatch[1];
            $commonNames[] = "sucursal $num";
            $commonNames[] = "suc $num";
            if ($num === '1') {
                $commonNames[] = 'central';
            }
            $street = $this->language->normalize(self::extractMainStreet($branch->direccion));
            if ($street !== '' && strlen($street) >= 4) {
                $commonNames[] = $street;
                $firstWord = explode(' ', $street)[0] ?? '';
                if (strlen($firstWord) >= 4) {
                    $commonNames[] = $firstWord;
                }
            }
        }
        $name = trim(preg_replace('/\b(farmacias?|fcia|srl|suc|sucursal|agencia|la|del|de)\b/', ' ', $name));
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if (preg_match('/^santidad divina (i|ii|iii|iv|v|vi|vii|viii|ix|x)\b/', $name, $roman)) {
            $commonNames[] = 'santidad ' . $roman[1];
        }

        $genericWords = ['terminal', 'casa', 'matriz', 'central', 'santidad', 'divina', 'parque', 'union', 'mercado', 'iii', 'iv'];
        $tokens = array_filter(
            [$name, $this->language->normalize((string) $branch->sucursal), ...explode(' ', $name)],
            fn ($alias) => (strlen($alias) >= 3 && !in_array($alias, $genericWords, true)) || ($alias === $name && strlen($alias) >= 3)
        );

        return array_values(array_unique(array_merge($commonNames, $parenthetical, $tokens)));
    }

    public function withoutBranch(string $message, Agencia $branch): string
    {
        $text = $this->language->normalize($message);
        $aliases = $this->aliases($branch);
        usort($aliases, fn ($first, $second) => strlen($second) <=> strlen($first));
        foreach ($aliases as $alias) {
            $text = preg_replace('/\b' . preg_quote($alias, '/') . '\b/', ' ', $text);
        }

        return trim($text);
    }

    public function formatMoment(CarbonImmutable $date, ?string $time = null): string
    {
        $days = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];
        $dayName = $days[$date->isoWeekday()] ?? 'hoy';
        $t = $time ?? $date->format('H:i');
        if (preg_match('/^(\d{1,2}):(\d{2})$/', $t, $m)) {
            $h = (int) $m[1];
            $min = $m[2];
            $period = $h >= 12 && $h < 24 ? 'p. m.' : 'a. m.';
            $h12 = $h % 12 === 0 ? 12 : $h % 12;
            return "$dayName $h12:$min $period";
        }

        return "$dayName " . $date->format('d/m/Y');
    }

    public function when(string $text): array
    {
        $text = preg_replace('/\b([ap])\s*\.\s*m\.?/', '$1m', $text);
        $now = CarbonImmutable::now(self::ZONE);
        $date = null;
        $months = [
            'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4, 'mayo' => 5, 'junio' => 6,
            'julio' => 7, 'agosto' => 8, 'septiembre' => 9, 'setiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
        ];
        if (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $text, $parts)) {
            if (!checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                return [null, null, '¿Qué fecha deseas consultar?'];
            }
            $date = sprintf('%04d-%02d-%02d', $parts[1], $parts[2], $parts[3]);
        } elseif (preg_match('/\b(\d{1,2})\s+(?:de\s+)?(' . implode('|', array_keys($months)) . ')(?:\s+(?:de|del)\s+(\d{4}))?\b/', $text, $parts)) {
            $day = (int) $parts[1];
            $month = $months[$parts[2]];
            $explicitYear = isset($parts[3]) && $parts[3] !== '' ? (int) $parts[3] : null;
            $year = $explicitYear ?? $now->year;
            if (!checkdate($month, $day, $year)) {
                return [null, null, '¿Qué fecha deseas consultar?'];
            }
            $candidate = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($explicitYear === null && $candidate < $now->toDateString() && checkdate($month, $day, $year + 1)) {
                $candidate = sprintf('%04d-%02d-%02d', $year + 1, $month, $day);
            }
            $date = $candidate;
        } elseif (preg_match('/\b(\d{1,2})\/(\d{1,2})(?:\/(\d{4}))?\b/', $text, $parts)) {
            $year = (int) ($parts[3] ?? $now->year);
            if (!checkdate((int) $parts[2], (int) $parts[1], $year)) {
                return [null, null, '¿Qué fecha deseas consultar?'];
            }
            $date = sprintf('%04d-%02d-%02d', $year, $parts[2], $parts[1]);
        } elseif (preg_match('/\b(pasado manana|manana|hoy)\b/', $text, $parts)) {
            $date = $now->addDays(match ($parts[1]) { 'pasado manana' => 2, 'manana' => 1, default => 0 })->toDateString();
        } elseif (preg_match('/\b(' . implode('|', self::DAYS) . ')\b/', $text, $parts)) {
            $day = array_search($parts[1], self::DAYS, true) + 1;
            $date = $now->addDays(($day - $now->isoWeekday() + 7) % 7)->toDateString();
        } elseif (preg_match('/\b(?:feriados?|feriando)\b/', $text)) {
            return [null, null, '¿Qué fecha del feriado deseas consultar?'];
        }

        $wordHours = [
            'una' => '1', 'dos' => '2', 'tres' => '3', 'cuatro' => '4', 'cinco' => '5', 'seis' => '6',
            'siete' => '7', 'ocho' => '8', 'nueve' => '9', 'diez' => '10', 'once' => '11', 'doce' => '12',
        ];
        $normalizedTimeText = preg_replace_callback(
            '/\b(a las?|tipo|como a las?|cerca de las?|pasadas las?)\s+(' . implode('|', array_keys($wordHours)) . ')\b/',
            fn ($m) => $m[1] . ' ' . $wordHours[$m[2]],
            $text
        );

        $time = null;
        if (preg_match('/\b(?:al?\s+)?mediodia\b/', $normalizedTimeText)) {
            $time = '12:00';
        } elseif (preg_match('/\b(?:a\s+(?:la\s+)?)?media\s*noche\b/', $normalizedTimeText)) {
            $time = '00:00';
        } elseif (preg_match('/\b(?:(?:a las?|tipo|como a las?|cerca de las?|pasadas las?)\s+(\d{1,2})|(\d{1,2})(?=\s*(?::|am\b|pm\b|de la (?:manana|tarde|noche|madrugada)|del mediodia)))\s*(?::([0-9]{2})|\s+y\s+(media|cuarto))?\s*(am|pm|de la manana|del mediodia|de la tarde|de la noche|de (?:la )?madrugada)?\b/', $normalizedTimeText, $parts)) {
            $hour = (int) ($parts[1] !== '' ? $parts[1] : $parts[2]);
            $minute = (int) (($parts[3] ?? '') !== '' ? $parts[3] : match ($parts[4] ?? '') { 'media' => 30, 'cuarto' => 15, default => 0 });
            $period = $parts[5] ?? '';
            if ($minute > 59 || $hour > 23 || ($period !== '' && ($hour > 12 || $hour === 0))) {
                return [$date, null, '¿Qué hora deseas consultar?'];
            }
            if ($period === '' && $hour >= 1 && $hour <= 12) {
                $candidate = sprintf('%d:%02d', $hour, $minute);
                return [$date, null, "¿Te refieres a las $candidate a. m. o p. m.?", $candidate];
            }
            if ($period !== '') {
                if ($hour === 12) {
                    $hour = in_array($period, ['am', 'de la noche', 'de madrugada', 'de la madrugada'], true) ? 0 : 12;
                } else {
                    $hour = $hour + (in_array($period, ['pm', 'de la tarde', 'de la noche'], true) ? 12 : 0);
                }
            }
            $time = sprintf('%02d:%02d', $hour, $minute);
        } elseif (preg_match('/\b(?:en|por|de)\s+la\s+madrugada\b/', $normalizedTimeText)) {
            $time = '02:00';
        }

        return [$date, $time, null];
    }

    public function mapUrl(Agencia $branch): ?string
    {
        $map = trim((string) $branch->gps);
        if (!filter_var($map, FILTER_VALIDATE_URL) || parse_url($map, PHP_URL_SCHEME) !== 'https') {
            $map = is_numeric($branch->latitud) && is_numeric($branch->longitud)
                && abs((float) $branch->latitud) <= 90 && abs((float) $branch->longitud) <= 180
                ? 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode("$branch->latitud,$branch->longitud")
                : '';
        }

        return $map !== '' ? $map : null;
    }

    public function briefSchedule(Agencia $branch, ?CarbonImmutable $date = null): ?string
    {
        $reported = $this->reportedSchedule($branch);
        if ($reported !== '') {
            return $reported;
        }

        $windows = $this->scheduled($branch, $date ?? CarbonImmutable::now(self::ZONE));
        if ($windows === null) {
            return null;
        }
        if (in_array(['00:00', '24:00'], $windows, true)) {
            return 'Atención las 24 horas';
        }
        if ($windows) {
            return implode(' · ', array_map(fn ($w) => "{$w[0]} a {$w[1]}", $windows));
        }

        return null;
    }

    public function details(Agencia $branch, bool $schedule, bool $address): string
    {
        $lines = ['*' . self::proseName($branch) . '*'];
        if ($schedule) {
            $text = $this->reportedSchedule($branch);
            if ($text) {
                $lines[] = 'Horario informado: ' . $text;
            } elseif ($this->scheduled($branch, CarbonImmutable::now(self::ZONE)) !== null) {
                $weekly = $branch->whatsapp_hours['weekly'];
                foreach (self::DAYS as $index => $day) {
                    $ranges = array_map(fn ($interval) => $interval['start'] . ' a ' . $interval['end'], $weekly[$index + 1]);
                    if ($ranges) {
                        $lines[] = ucfirst($day) . ': ' . implode(', ', $ranges);
                    }
                }
                if (count($lines) === 1) {
                    $lines[] = 'Sin atención semanal programada.';
                }
            } else {
                $lines[] = 'Horario por confirmar.';
            }
        }
        if ($address) {
            $lines[] = 'Dirección: ' . (trim((string) $branch->direccion) ?: 'por confirmar.');
            if ($map = $this->mapUrl($branch)) {
                $lines[] = 'Mapa: ' . $map;
            }
        }

        return implode("\n", $lines);
    }

    public function directoryMessages(Collection $branches, CarbonImmutable $date, ?string $checkTime = null, bool $hoursOnly = false, bool $addressOnly = false, ?string $customHeading = null): array
    {
        $heading = $customHeading ?? match (true) {
            $hoursOnly => 'Estos son los horarios de nuestras sucursales:',
            $addressOnly => 'Estas son las direcciones de nuestras sucursales:',
            default => '*Sucursales de Santidad Divina*',
        };
        $messages = [];
        $message = $heading;

        foreach ($branches as $branch) {
            $name = Str::squish(str_replace('*', '', self::proseName($branch)));
            $address = Str::squish((string) $branch->direccion) ?: 'Por confirmar';
            $hours = '';
            if (!$addressOnly) {
                $windows = $this->scheduled($branch, $date);
                if ($windows === null) {
                    $hours = 'Horario habitual: ' . ($this->reportedSchedule($branch) ?: 'Por confirmar');
                } else {
                    $ranges = array_map(fn ($window) => implode('–', $window), $windows);
                    $label = $date->isToday() ? 'de hoy' : 'del ' . $date->format('d/m/Y');
                    $hours = "Horario $label: " . ($ranges ? implode(' · ', $ranges) : 'Sin atención programada');
                    if ($checkTime !== null && $windows) {
                        $hours .= $this->isWithinHours($windows, $checkTime)
                            ? "\nEn horario a las $checkTime"
                            : "\nFuera de horario a las $checkTime";
                    }
                }
            }

            $lines = ["*📍 $name*"];
            if (!$hoursOnly) {
                $lines[] = $addressOnly ? $address : "Dirección: $address";
            }
            if (!$addressOnly && $hours !== '') {
                $lines[] = $hours;
            }
            $entry = "\n\n" . implode("\n", $lines);
            if (mb_strlen($message . $entry) > self::DIRECTORY_MESSAGE_LENGTH) {
                $messages[] = $message;
                $message = match (true) {
                    $hoursOnly => '*Horarios · continuación*',
                    $addressOnly => '*Direcciones · continuación*',
                    default => '*Sucursales de Santidad Divina · continuación*',
                };
            }
            $message .= $entry;
        }

        $messages[] = $message;

        return $messages;
    }

    public function isWithinHours(array $windows, string $time): bool
    {
        return collect($windows)->contains(fn ($window) => $time >= $window[0] && $time < $window[1]);
    }

    private function reportedSchedule(Agencia $branch): string
    {
        $parts = [Str::squish((string) $branch->atencion), Str::squish((string) $branch->horario)];

        return implode(' · ', array_unique(array_filter($parts)));
    }

    public function scheduled(Agencia $branch, CarbonImmutable $date): ?array
    {
        $hours = $branch->whatsapp_hours;
        if (!is_array($hours) || !is_array($hours['weekly'] ?? null) || array_diff(range(1, 7), array_keys($hours['weekly']))) {
            return null;
        }

        $date = $date->setTimezone(self::ZONE)->startOfDay();
        $exceptions = is_array($hours['exceptions'] ?? null) ? $hours['exceptions'] : [];
        $today = $exceptions[$date->toDateString()] ?? $hours['weekly'][$date->isoWeekday()];
        $windows = [];
        if (!array_key_exists($date->toDateString(), $exceptions)) {
            $yesterday = $date->subDay();
            foreach ($exceptions[$yesterday->toDateString()] ?? $hours['weekly'][$yesterday->isoWeekday()] as $interval) {
                if ($interval['end'] < $interval['start'] && $interval['end'] !== '00:00') {
                    $windows[] = ['00:00', $interval['end']];
                }
            }
        }
        foreach ($today as $interval) {
            $windows[] = [$interval['start'], $interval['end'] <= $interval['start'] ? '24:00' : $interval['end']];
        }

        return $windows;
    }

    public function nearest(Collection $branches, float $lat, float $lng): ?Agencia
    {
        return $branches->filter(fn (Agencia $branch) => is_numeric($branch->latitud) && is_numeric($branch->longitud)
                && abs((float) $branch->latitud) <= 90 && abs((float) $branch->longitud) <= 180)
            ->sortBy(fn (Agencia $branch) => sin(deg2rad((float) $branch->latitud - $lat) / 2) ** 2
                + cos(deg2rad($lat)) * cos(deg2rad((float) $branch->latitud)) * sin(deg2rad((float) $branch->longitud - $lng) / 2) ** 2)
            ->first();
    }
}
