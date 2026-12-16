<?php

namespace App\Services;

use App\Models\Agencia;
use App\Models\SupportCase;

class WhatsAppReplyComposer
{
    private const MENU = [
        1 => 'Horarios y ubicación',
        2 => 'Consultar producto',
        3 => 'Hacer un pedido',
        4 => 'Hablar con persona',
    ];

    public function compose(SupportCase $case, string $message, ?string $choice, ?array $plan, string $tone): array
    {
        [$text, $step, $interactive, $followUps] =
            ($plan['reply'] ?? $this->nextReply($case->whatsapp_bot_step, $message, $choice)) + [2 => null, 3 => []];
        if ($plan && ($plan['introduce'] ?? true) && $case->whatsapp_bot_step === null && $case->mode === 'bot') {
            $text = "¡Hola! 😊 Qué gusto saludarte, te atiende *Farmacias Santidad Divina*.\n\n" . $text;
        } elseif ($tone === 'cordial' && ($plan['introduce'] ?? true)) {
            $text = "Con gusto.\n\n" . $text;
        }

        if ($case->source !== 'messenger' && ($interactive['type'] ?? '') === 'list'
            && in_array('support:greet:products', array_column($interactive['action']['sections'][0]['rows'] ?? [], 'id'), true)) {
            if (!str_contains(mb_strtolower($text), 'desliz') && mb_strlen($text) <= 970) {
                $text .= "\n\nDesliza para ver las opciones.";
            }
            $interactive = $this->greetingCarousel($text);
        }

        if (!empty($plan['availability_directory']) && $interactive === null && mb_strlen($text) > 760) {
            $parts = [];
            $current = '';
            foreach (explode("\n\n", $text) as $block) {
                $next = $current === '' ? $block : "$current\n\n$block";
                if ($current !== '' && mb_strlen($next) > 760) {
                    $parts[] = [$current, null];
                    $current = $block;
                } else {
                    $current = $next;
                }
            }
            $parts[] = [$current, null];

            return [$step, [...$parts, ...$followUps]];
        }

        return [$step, [[$text, $interactive], ...$followUps]];
    }

    private function greetingCarousel(string $text): array
    {
        $groups = [
            ['consultas', 'Consultas frecuentes', [
                'support:greet:products' => 'Consultar producto',
                'support:greet:branches' => 'Ver sucursales',
            ]],
            ['atencion', 'Promociones y ayuda', [
                'support:product:promotions' => 'Ver promociones',
                'support:product:pharmacist' => 'Hablar Farmacéutico',
            ]],
            ['en-linea', 'Santidad Divina en línea', [
                'support:greet:store' => 'Tienda en línea',
                'support:greet:android' => 'App para Android',
            ]],
        ];
        $cards = [];
        foreach ($groups as $index => [$cover, $title, $options]) {
            $path = "messenger/{$cover}.jpg";
            $url = secure_asset($path);
            if (!is_file(public_path($path)) || in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1'], true)) {
                $url = 'https://farmaciasantidaddivina.com/tienda/logo.png';
            }
            $buttons = [];
            foreach ($options as $id => $label) {
                $buttons[] = ['type' => 'quick_reply', 'quick_reply' => ['id' => $id, 'title' => $label]];
            }
            // Formato de tarjeta validado en Graph v27 con dos respuestas rápidas.
            $cards[] = [
                'card_index' => $index, 'type' => 'cta_url',
                'header' => ['type' => 'image', 'image' => ['link' => $url]],
                'body' => ['text' => "*{$title}*"],
                'action' => ['buttons' => $buttons],
            ];
        }

        return ['type' => 'carousel', 'body' => ['text' => $text], 'action' => ['cards' => $cards]];
    }

    public function context(?array $plan, ?string $step): array
    {
        return $plan['context'] ?? match ($step) {
            'branch' => ['intents' => ['horario', 'direccion'], 'pending' => 'branch'],
            'product' => ['intents' => ['producto'], 'pending' => 'product'],
            'order' => ['intents' => ['pedido'], 'pending' => 'product'],
            default => [],
        };
    }

    private function nextReply(?string $step, string $message, ?string $choice): array
    {
        $option = $choice ? substr($choice, -1) : trim($message);

        return match ($option) {
            '1' => $this->branchList(),
            '2' => ['Indícanos el nombre del producto, su presentación y la sucursal que prefieres.', 'product'],
            '3' => ['Dime el nombre, la presentación y la cantidad de un producto no regulado para que el equipo revise tu solicitud.', 'order'],
            default => $this->menu($step === null ? "¡Hola! 😊 Bienvenido a *Farmacias Santidad Divina*.\n\n" : ''),
        };
    }

    private function menu(string $intro = ''): array
    {
        $body = $intro . '¿En qué podemos ayudarte?';
        $first = $this->menuButtons($body, [1, 2, 3]);
        $second = $this->menuButtons('¿Prefieres hablar con una persona?', [4]);

        return [$first[0], 'menu', $first[1], [$second]];
    }

    private function menuButtons(string $body, array $options): array
    {
        $lines = [];
        $buttons = [];
        foreach ($options as $option) {
            $title = self::MENU[$option];
            $lines[] = "$option. $title";
            $buttons[] = ['type' => 'reply', 'reply' => ['id' => "support:menu:$option", 'title' => $title]];
        }

        return [
            $body . "\n\nResponde con el número de tu opción:\n" . implode("\n", $lines),
            ['type' => 'button', 'body' => ['text' => $body], 'action' => ['buttons' => $buttons]],
        ];
    }

    private function branchList(): array
    {
        $branches = WhatsAppBranchDirectory::sortBranches(
            Agencia::where('status', 'ACTIVO')->orderBy('id')->get(['id', 'nombre', 'direccion'])
        );
        if ($branches->isEmpty()) {
            return $this->menu("Por el momento no tenemos sucursales disponibles en el menú.\n\n");
        }

        $options = $branches->map(function (Agencia $branch) {
            $title = WhatsAppBranchDirectory::friendlyTitle($branch, 32);
            $addr = trim((string) $branch->direccion);
            return "{$branch->id}. {$title}" . ($addr !== '' ? " — 📍 {$addr}" : '');
        })->implode("\n");

        $interactive = null;
        if ($branches->count() <= 10) {
            $rows = $branches->map(fn (Agencia $branch) => WhatsAppBranchDirectory::menuRow($branch, '📍 '))->all();
            $interactive = $this->listMessage("Elige una sucursal para ver su horario y ubicación.\n\nEscribe 0 para volver al menú.", 'Ver sucursales', 'Nuestras sucursales', $rows);
        }

        return ["Elige una sucursal por su número:\n$options\n\nEscribe 0 para volver al menú.", 'branch', $interactive];
    }

    private function listMessage(string $body, string $button, string $section, array $rows): array
    {
        return [
            'type' => 'list',
            'body' => ['text' => $body],
            'action' => ['button' => $button, 'sections' => [['title' => $section, 'rows' => $rows]]],
        ];
    }

}
