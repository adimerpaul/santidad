<?php

namespace App\Http\Controllers;

use App\Models\Agencia;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\SupportMessage;
use App\Services\SupportRealtime;
use App\Services\WhatsAppTestReplies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class SupportCaseController extends Controller
{
    public function realtimeTicket(Request $request, SupportRealtime $realtime)
    {
        return response()->json(['ticket' => $realtime->ticket($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function summary(Request $request)
    {
        $base = SupportCase::visibleTo($request->user());

        $newCases = (clone $base)
            ->where('status', 'pending')
            ->where('mode', 'manual')
            ->with('lastMessage')
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get(['id', 'customer_name', 'source', 'status', 'mode', 'updated_at']);

        $newCount = (clone $base)
            ->where('status', 'pending')
            ->where('mode', 'manual')
            ->count();

        $openManual = (clone $base)
            ->where('status', 'open')
            ->where('mode', 'manual')
            ->with('lastMessage')
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get(['id', 'customer_name', 'source', 'status', 'mode', 'updated_at']);

        $awaitingCases = $openManual
            ->filter(fn (SupportCase $c) => $c->lastMessage?->author === 'customer')
            ->values();

        $awaitingCount = $awaitingCases->count();
        $urgentPool = $newCases->concat($awaitingCases)->sortByDesc(fn (SupportCase $c) => [
            (int) ($c->lastMessage?->id ?? 0),
            $c->updated_at?->timestamp ?? 0,
        ])->values();

        $tokens = $urgentPool->map(fn (SupportCase $c) => $c->id . ':' . ((int) ($c->lastMessage?->id ?? 0)))->all();
        $latest = $urgentPool->first();

        return response()->json([
            'new_count' => $newCount,
            'awaiting_count' => $awaitingCount,
            'attention_count' => $newCount + $awaitingCount,
            'tokens' => $tokens,
            'latest_urgent' => $latest ? [
                'id' => $latest->id,
                'name' => $latest->customer_name,
                'preview' => mb_substr(trim((string) preg_replace('/\*([^*\n]+)\*/u', '$1', (string) ($latest->lastMessage?->text ?? 'Nueva solicitud'))), 0, 110),
                'token' => $latest->id . ':' . ((int) ($latest->lastMessage?->id ?? 0)),
                'is_new' => $latest->status === 'pending',
            ] : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => 'nullable|string|max:160',
            'status' => 'nullable|in:pending,open,resolved',
            'branch' => 'nullable|integer|min:0',
        ]);

        $query = SupportCase::visibleTo($request->user())
            ->with(['agencia:id,nombre,direccion', 'order:id,order_number,total', 'lastMessage']);
        if (isset($data['branch']) && $this->isAdmin($request)) {
            $query->where('agencia_id', $data['branch'] ?: null);
        }
        if (isset($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (!empty($data['search'])) {
            $pattern = '%' . $data['search'] . '%';
            $query->where(function ($query) use ($pattern) {
                $query->where('customer_name', 'like', $pattern)
                    ->orWhereHas('order', fn ($order) => $order->where('order_number', 'like', $pattern));
            });
        }

        return $query->orderByDesc('updated_at')->orderByDesc('id')->paginate(25)
            ->through(fn (SupportCase $case) => $this->present($case));
    }

    public function branches(Request $request)
    {
        abort_unless($this->isAdmin($request), 403);

        return \App\Services\WhatsAppBranchDirectory::sortBranches(
            Agencia::where('status', 'ACTIVO')->orderBy('id')->get(['id', 'nombre', 'direccion'])
        )->map(fn (Agencia $a) => [
            'id' => $a->id,
            'nombre' => $a->nombre,
            'etiqueta' => \App\Services\WhatsAppBranchDirectory::friendlyTitle($a, 34),
            'direccion' => $a->direccion,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'order_number' => 'nullable|string|max:120',
            'customer_name' => 'required_without:order_number|nullable|string|max:160',
            'message' => 'nullable|string|max:2000',
        ]);
        $user = $request->user();

        $case = DB::transaction(function () use ($data, $request, $user) {
            if (!empty($data['order_number'])) {
                $order = Order::where('order_number', $data['order_number'])
                    ->whereIn('source', ['web', 'app'])->lockForUpdate()->firstOrFail();
                $branch = Agencia::whereKey((int) ($order->meta['sucursal_id'] ?? 0))->value('id');
                abort_unless($this->isAdmin($request) || ($branch && (int) $branch === (int) $user->agencia_id), 404);

                return SupportCase::firstOrCreate(['order_id' => $order->id], [
                    'agencia_id' => $branch,
                    'customer_name' => mb_substr($order->customer_name ?: 'Cliente del pedido', 0, 160),
                    'source' => $order->source,
                ]);
            }

            abort_unless($this->isAdmin($request), 403);
            $case = SupportCase::create([
                'customer_name' => $data['customer_name'],
                'source' => 'direct',
            ]);
            if (!empty($data['message'])) {
                $case->messages()->create(['author' => 'customer', 'text' => $data['message'], 'user_id' => $user->id]);
            }

            return $case;
        });

        return $this->show($request, $case->id);
    }

    public function show(Request $request, int $id)
    {
        $data = $request->validate(['before' => 'nullable|integer|min:1']);
        $case = SupportCase::visibleTo($request->user())
            ->with(['agencia:id,nombre,direccion', 'order.items', 'lastMessage'])->findOrFail($id);
        $messages = $case->messages()->when(isset($data['before']), fn ($query) => $query->where('id', '<', $data['before']))
            ->orderByDesc('id')->limit(51)->get();
        $more = $messages->count() > 50;
        $messages = $messages->take(50)->reverse()->values();
        $messages->where('author', 'agent')->load('operator:id,name');

        return $this->present($case) + [
            'messages' => $messages->map(fn (SupportMessage $message) => $this->message($message)),
            'before' => $more ? $messages->first()->id : null,
        ];
    }

    public function addMessage(Request $request, int $id)
    {
        $data = $request->validate(['author' => 'required|in:note,agent', 'text' => 'required|string|max:2000']);
        $isAdmin = $this->isAdmin($request);
        $message = DB::transaction(function () use ($request, $id, $data, $isAdmin) {
            $case = $this->lockedCase($request, $id);
            abort_if($case->status === 'resolved', 422, 'Reabre el caso antes de agregar un mensaje.');
            abort_if($data['author'] === 'agent' && ($case->mode !== 'manual' || (!$case->agencia_id && !$isAdmin)), 422,
                'Activa la atención manual para guardar una respuesta.');
            if ($data['author'] === 'agent') {
                if ($case->status === 'pending') {
                    $case->status = 'open';
                }
                if (!$case->agencia_id && $case->whatsapp_handoff_reason) {
                    $case->whatsapp_handoff_reason = null;
                }
                if ($case->isDirty()) {
                    $case->save();
                }
            }
            $case->touch();

            return $case->messages()->create($data + ['user_id' => $request->user()->id]);
        });

        return response()->json($this->message($message, true), 201);
    }

    public function sendWhatsAppReply(Request $request, int $id, WhatsAppTestReplies $whatsapp, SupportRealtime $realtime)
    {
        $data = $request->validate(['text' => 'required|string|max:2000', 'request_id' => 'required|uuid']);
        $isAdmin = $this->isAdmin($request);
        [$reply, $recipient] = DB::transaction(function () use ($request, $id, $data, $whatsapp, $isAdmin) {
            $case = $this->lockedCase($request, $id);
            abort_unless($case->source === 'whatsapp', 422, 'Esta conversación no pertenece a WhatsApp.');
            $existing = $case->messages()->where('whatsapp_send_key', $data['request_id'])->first();
            if ($existing) {
                abort_unless($existing->text === $data['text'], 409, 'Esta solicitud ya se usó para otro texto.');
                return [$existing, null];
            }

            abort_unless(($case->agencia_id || $isAdmin) && $case->mode === 'manual' && $case->status !== 'resolved', 422,
                'Activa la atención manual para responder.');
            abort_unless($whatsapp->isConfigured(), 503, 'Falta configurar el token de envío de WhatsApp de prueba.');
            abort_unless($case->whatsapp_phone_id === $whatsapp->phoneId() && $case->whatsapp_recipient &&
                $case->whatsapp_last_inbound > now()->timestamp - 86400, 422,
                'Pide un mensaje nuevo al número de prueba para abrir la ventana de respuesta de WhatsApp.');

            $reply = $case->messages()->create([
                'author' => 'agent',
                'text' => $data['text'],
                'user_id' => $request->user()->id,
                'whatsapp_send_key' => $data['request_id'],
                'whatsapp_state' => 'sending',
            ]);
            $case->touch();

            return [$reply, $case->whatsapp_recipient];
        }, 3);

        if ($recipient === null) {
            return $this->message($reply, true);
        }

        [$state, $messageId, $diagnostic] = $whatsapp->send($recipient, $reply->text);
        $branch = DB::transaction(function () use ($id, $reply, $state, $messageId) {
            $case = SupportCase::lockForUpdate()->findOrFail($id);
            $reply->whatsapp_state = $state;
            $reply->whatsapp_message_id = $messageId;
            $reply->save();
            if ($state === 'accepted') {
                if ($case->status === 'pending') {
                    $case->status = 'open';
                }
                if (!$case->agencia_id && $case->whatsapp_handoff_reason) {
                    $case->whatsapp_handoff_reason = null;
                }
                if ($case->isDirty()) {
                    $case->save();
                }
            }
            $case->touch();

            return $case->agencia_id === null ? null : (int) $case->agencia_id;
        }, 3);
        if ($diagnostic !== null) {
            Log::warning('Respuesta inesperada al enviar por WhatsApp', [
                'case_id' => $id,
                'reply_id' => $reply->id,
                'state' => $state,
            ] + $diagnostic);
        }
        $realtime->notify([['id' => $id, 'branch' => $branch]]);

        $result = $this->message($reply, true);
        if ($state === 'failed') {
            $code = $diagnostic['code'];
            $hint = match ($code) {
                190 => 'Meta rechazó el token de acceso. Revisa si sigue vigente y pertenece a la app de prueba.',
                10, 200, 131005 => 'Meta rechazó los permisos de envío. Revisa whatsapp_business_messaging para el número de prueba.',
                131047 => 'La ventana de respuesta se cerró. Envía un mensaje nuevo desde el celular al número de prueba.',
                default => 'Meta rechazó el envío. Revisa la configuración de WhatsApp de prueba.',
            };
            $result['whatsapp_error'] = $code === null ? $hint : $hint . " Código de Meta $code.";
        }

        return response()->json($result, 201);
    }

    public function update(Request $request, int $id)
    {
        $data = $request->validate(['action' => 'required|in:manual,bot,resolve,reopen']);
        $isAdmin = $this->isAdmin($request);
        DB::transaction(function () use ($request, $id, $data, $isAdmin) {
            $case = $this->lockedCase($request, $id);
            $action = $data['action'];
            if ($action === 'bot') {
                abort_if((!$case->agencia_id && !$isAdmin) || $case->status === 'resolved', 422, 'Asigna una sucursal y abre el caso primero.');
            }
            if ($action === 'manual') {
                abort_if($case->status === 'resolved', 422, 'Reabre el caso primero.');
            }
            if ($action === 'reopen' && $case->status !== 'resolved') {
                return;
            }
            $wasPendingUnassigned = !$case->agencia_id && $case->status === 'pending';
            $case->mode = $action === 'bot' ? 'bot' : 'manual';
            if (($case->isDirty('mode') || ($action === 'manual' && $wasPendingUnassigned)) && $case->source === 'whatsapp') {
                $case->whatsapp_bot_step = null;
                $case->whatsapp_context = null;
                $case->whatsapp_context_expires_at = null;
                $case->whatsapp_indicator = $action === 'bot' ? 'automatic' : null;
                $case->whatsapp_handoff_reason = null;
            }
            if ($action === 'resolve') {
                $case->status = 'resolved';
            } elseif ($action === 'manual' && $isAdmin) {
                $case->status = 'open';
            } elseif ($action === 'bot' && !$case->agencia_id) {
                $case->status = 'pending';
            } elseif ($case->agencia_id) {
                $case->status = 'open';
            } else {
                $case->status = 'pending';
            }
            if ($case->isDirty()) {
                $case->save();
                $labels = [
                    'manual' => 'Atención manual activada.',
                    'bot' => $this->botEnabled($case)
                        ? 'Bot activado para los próximos mensajes.'
                        : 'Modo bot guardado. Las respuestas automáticas están pendientes.',
                    'resolve' => 'Atención resuelta.',
                    'reopen' => 'Atención reabierta en modo manual.',
                ];
                $case->messages()->create(['user_id' => $request->user()->id, 'author' => 'system', 'text' => $labels[$action]]);
            }
        });

        return $this->show($request, $id);
    }

    public function assign(Request $request, int $id)
    {
        abort_unless($this->isAdmin($request), 403);
        $data = $request->validate([
            'agencia_id' => ['required', 'integer', Rule::exists('agencias', 'id')->where('status', 'ACTIVO')],
        ]);
        DB::transaction(function () use ($request, $id, $data) {
            $case = $this->lockedCase($request, $id);
            if ((int) $case->agencia_id === (int) $data['agencia_id']) {
                return;
            }
            $case->update(['agencia_id' => $data['agencia_id'], 'mode' => 'manual']);
            $case->messages()->create([
                'user_id' => $request->user()->id,
                'author' => 'system',
                'text' => 'Sucursal de atención actualizada.',
            ]);
        });

        return $this->show($request, $id);
    }

    public function destroy(Request $request, int $id, SupportRealtime $realtime)
    {
        abort_unless($this->isAdmin($request), 403);

        $branch = DB::transaction(function () use ($request, $id) {
            $case = $this->lockedCase($request, $id);
            $branch = $case->agencia_id;
            $case->delete();

            return $branch === null ? null : (int) $branch;
        }, 3);
        $realtime->notify([['id' => $id, 'branch' => $branch]]);

        return response()->noContent();
    }

    private function lockedCase(Request $request, int $id): SupportCase
    {
        return SupportCase::visibleTo($request->user())->lockForUpdate()->findOrFail($id);
    }

    private function isAdmin(Request $request): bool
    {
        return (int) $request->user()->id === 1;
    }

    private function present(SupportCase $case): array
    {
        $order = $case->order;
        $agencia = $case->agencia;
        return [
            'id' => $case->id,
            'name' => $case->customer_name,
            'initials' => $this->initials($case->customer_name),
            'branch_id' => $case->agencia_id,
            'branch' => $agencia?->nombre ?? 'Sin asignar',
            'branch_label' => $agencia ? \App\Services\WhatsAppBranchDirectory::friendlyTitle($agencia, 32) : 'Sin asignar',
            'branch_address' => $agencia?->direccion,
            'source' => $case->source,
            'status' => $case->status,
            'mode' => $case->mode,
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
        return $case->source === 'whatsapp' && app(\App\Services\WhatsAppSupportBot::class)->enabled();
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
            'author_initials' => $operator?->name ? $this->initials($operator->name) : null,
            'text' => $message->text,
            'at' => $message->created_at->toISOString(),
            'whatsapp_state' => $message->whatsapp_state,
            'image' => $payload['image'] ?? null,
            'interactive' => $payload['interactive'] ?? null,
            'media' => $media,
        ];
    }

    public function streamMedia(Request $request, int $caseId, int $messageId, WhatsAppTestReplies $whatsapp)
    {
        $expires = filter_var($request->query('expires'), FILTER_VALIDATE_INT);
        $sig = (string) $request->query('sig', '');
        abort_if(!$expires || $expires < now()->timestamp || $sig === '', 403, 'Enlace multimedia expirado.');

        $message = SupportMessage::where('support_case_id', $caseId)->findOrFail($messageId);
        $payload = is_array($message->payload ?? null) ? $message->payload : [];
        $mediaId = (string) ($payload['media']['id'] ?? '');
        abort_if($mediaId === '', 404);

        $expected = $this->mediaSignature($caseId, $messageId, $mediaId, $expires);
        abort_unless(hash_equals($expected, $sig), 403, 'Firma multimedia inválida.');

        $fetched = $whatsapp->fetchMedia($mediaId);
        abort_if($fetched === null, 404, 'El archivo multimedia ya no está disponible en WhatsApp.');

        $rawMime = strtolower(trim((string) ($fetched['mime_type'] ?? ($payload['media']['mime'] ?? 'application/octet-stream'))));
        $inlineAllowed = [
            'image/jpeg', 'image/png', 'image/webp', 'image/gif',
            'video/mp4', 'video/3gpp', 'video/webm',
            'audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/amr', 'audio/opus',
            'application/pdf',
        ];
        $isInline = in_array($rawMime, $inlineAllowed, true);
        $safeMime = $isInline ? $rawMime : 'application/octet-stream';

        $extMap = [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
            'video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/webm' => 'webm',
            'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
            'application/pdf' => 'pdf',
        ];
        $defaultName = 'whatsapp-' . $messageId . '.' . ($extMap[$safeMime] ?? 'bin');
        $rawFilename = (string) ($payload['media']['filename'] ?? '');
        $cleanFilename = preg_replace('/[^a-zA-Z0-9._-]+/', '_', $rawFilename);
        $safeFilename = $cleanFilename !== '' ? $cleanFilename : $defaultName;

        return response($fetched['body'], 200, [
            'Content-Type' => $safeMime,
            'Content-Length' => (string) strlen($fetched['body']),
            'Content-Disposition' => ($isInline ? 'inline' : 'attachment') . '; filename="' . $safeFilename . '"',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'",
        ]);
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
