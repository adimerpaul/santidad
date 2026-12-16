<?php

namespace App\Http\Controllers;

use App\Models\Agencia;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\SupportMessage;
use App\Services\MessengerReplies;
use App\Services\PresentsSupportInbox;
use App\Services\SupportRealtime;
use App\Services\WhatsAppTestReplies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class SupportCaseController extends Controller
{
    use PresentsSupportInbox;

    public function realtimeTicket(Request $request, SupportRealtime $realtime)
    {
        return response()->json(['ticket' => $realtime->ticket($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function summary(Request $request, SupportRealtime $realtime)
    {
        return response()->json($realtime->summary(SupportCase::visibleTo($request->user())))
            ->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'search' => 'nullable|string|max:160',
            'status' => 'nullable|in:pending,open,resolved,vendors',
            'branch' => 'nullable|integer|min:0',
            'tag' => ['nullable', 'string', Rule::in(SupportCase::CUSTOMER_TAGS)],
        ]);

        $hasVendorCol = \App\Services\SupportVendorDirectory::hasVendorColumn();
        $hasTagsCol = SupportCase::hasCustomerTagsColumn();
        $hasVendedorsTable = \Illuminate\Support\Facades\Schema::hasTable('vendedors');
        $hasClientsTable = \Illuminate\Support\Facades\Schema::hasTable('clients');

        $query = SupportCase::visibleTo($request->user())
            ->with($this->inboxRelations());

        if (($data['status'] ?? null) === 'vendors') {
            abort_unless($this->isAdmin($request), 403);
            if ($hasVendorCol) {
                $query->where('is_vendor', true);
            } else {
                $query->whereRaw('1 = 0');
            }
        } else {
            if (isset($data['branch']) && $this->isAdmin($request)) {
                $query->where('agencia_id', $data['branch'] ?: null);
            }
            if (isset($data['status'])) {
                $query->where('status', $data['status']);
                if ($hasVendorCol) {
                    $query->where('is_vendor', false);
                }
            }
            if (!empty($data['tag'])) {
                if ($hasTagsCol) {
                    if ($hasVendorCol) {
                        $query->where('is_vendor', false);
                    }
                    $query->where('customer_tags', 'like', '%"' . $data['tag'] . '"%');
                } else {
                    $query->whereRaw('1 = 0');
                }
            }
        }

        if (!empty($data['search'])) {
            $pattern = '%' . $data['search'] . '%';
            $asciiSearch = strtolower(strtr(trim($data['search']), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u']));
            $matchedTagSlug = match (true) {
                str_contains('compro', $asciiSearch) && strlen($asciiSearch) >= 4 => 'compro',
                str_contains('encomienda', $asciiSearch) && strlen($asciiSearch) >= 4 => 'encomienda',
                default => null,
            };
            $query->where(function ($query) use ($pattern, $hasVendedorsTable, $hasClientsTable, $hasTagsCol, $matchedTagSlug) {
                $query->where('customer_name', 'like', $pattern)
                    ->orWhereHas('order', fn ($order) => $order->where('order_number', 'like', $pattern));
                if ($hasVendedorsTable && $hasClientsTable) {
                    $query->orWhereHas('vendedor.client', fn ($client) => $client->where('nombreRazonSocial', 'like', $pattern));
                }
                if ($hasTagsCol && $matchedTagSlug !== null) {
                    $query->orWhere('customer_tags', 'like', '%"' . $matchedTagSlug . '"%');
                }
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

    public function store(Request $request, SupportRealtime $realtime)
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

        if ($case->wasRecentlyCreated) {
            $realtime->notify([['id' => $case->id, 'branch' => $case->agencia_id]]);
        }

        return $this->show($request, $case->id);
    }

    public function show(Request $request, int $id)
    {
        $data = $request->validate(['before' => 'nullable|integer|min:1']);
        $case = SupportCase::visibleTo($request->user())
            ->with($this->inboxRelations(true))->findOrFail($id);
        $messages = $case->messages()->when(isset($data['before']), fn ($query) => $query->where('id', '<', $data['before']))
            ->orderByDesc('id')->limit(51)->get();
        $more = $messages->count() > 50;
        $messages = $messages->take(50)->reverse()->values();
        $messages->where('author', 'agent')->load('operator:id,name');

        return $this->present($case) + [
            'customer_phone' => $case->source === 'whatsapp' && preg_match('/\A[1-9][0-9]{6,14}\z/', (string) $case->whatsapp_recipient)
                ? '+' . $case->whatsapp_recipient : null,
            'messages' => $messages->map(fn (SupportMessage $message) => $this->message($message)),
            'before' => $more ? $messages->first()->id : null,
        ];
    }

    public function addMessage(Request $request, int $id, SupportRealtime $realtime)
    {
        $data = $request->validate(['author' => 'required|in:note,agent', 'text' => 'required|string|max:2000']);
        $isAdmin = $this->isAdmin($request);
        [$message, $branch] = DB::transaction(function () use ($request, $id, $data, $isAdmin) {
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

            return [$case->messages()->create($data + ['user_id' => $request->user()->id]), $case->agencia_id];
        });

        $realtime->notify([['id' => $id, 'branch' => $branch, 'message_ids' => [$message->id]]]);

        return response()->json($this->message($message, true), 201);
    }

    public function sendMessengerReply(Request $request, int $id, MessengerReplies $messenger, SupportRealtime $realtime)
    {
        $data = $request->validate([
            'text' => 'nullable|required_without:image|prohibits:image|string|max:2000',
            'image' => 'nullable|required_without:text|file|image|mimetypes:image/jpeg,image/png|max:5120',
            'request_id' => 'required|uuid',
        ], ['text.prohibits' => 'Envía la foto y el texto en mensajes separados.']);
        $image = $request->file('image');
        [$reply, $recipient] = DB::transaction(fn () => $messenger->reserve(
            $this->lockedCase($request, $id), (int) $request->user()->id,
            $data['request_id'], $data['text'] ?? '', $image
        ), 3);

        if ($recipient !== null) {
            $result = $messenger->send($reply, $recipient, $image);
            $branch = DB::transaction(function () use ($id, $reply, $result) {
                $case = SupportCase::lockForUpdate()->findOrFail($id);
                $payload = $result + $reply->payload;
                if (!empty($result['storage_error'])) {
                    unset($payload['media']);
                }
                $reply->payload = $payload;
                $reply->save();
                if ($result['messenger_state'] === 'accepted' && $case->status === 'pending') {
                    $case->status = 'open';
                }
                $case->touch();
                return $case->agencia_id === null ? null : (int) $case->agencia_id;
            }, 3);
            $realtime->notify([['id' => $id, 'branch' => $branch, 'message_ids' => [$reply->id]]]);
        }

        $response = $this->message($reply, true);
        if ($response['messenger_state'] === 'failed') {
            $response['messenger_error'] = !empty($reply->payload['storage_error'])
                ? 'No se pudo guardar la imagen. Revisa el almacenamiento del servidor.'
                : match ($reply->payload['code'] ?? 0) {
                    190 => 'Revisa el token de acceso de la página de Facebook.',
                    10, 200 => 'Revisa el permiso pages_messaging y la ventana de respuesta de 24 horas.',
                    default => 'Messenger rechazó el envío. Revisa los permisos y el contenido.',
                };
        }
        return response()->json($response, $recipient === null ? 200 : 201);
    }

    public function sendWhatsAppReply(Request $request, int $id, WhatsAppTestReplies $whatsapp, SupportRealtime $realtime)
    {
        $image = $request->file('image');
        $data = $request->validate([
            'text' => ['nullable', 'required_without:image', 'string', $image ? 'max:1024' : 'max:2000'],
            'image' => 'nullable|file|image|mimetypes:image/jpeg,image/png|max:5120',
            'request_id' => 'required|uuid',
        ], [
            'image.image' => 'Selecciona una imagen JPG o PNG válida.',
            'image.mimetypes' => 'Selecciona una imagen JPG o PNG.',
            'image.max' => 'La imagen debe pesar hasta 5 MB.',
            'image.uploaded' => 'No se pudo cargar la imagen. Comprueba que pese hasta 5 MB.',
        ]);
        $text = $data['text'] ?? '';
        $imageHash = $image ? hash_file('sha256', $image->getPathname()) : null;
        $mime = $image?->getMimeType();
        $isAdmin = $this->isAdmin($request);
        [$reply, $recipient] = DB::transaction(function () use ($request, $id, $data, $text, $imageHash, $whatsapp, $isAdmin) {
            $case = $this->lockedCase($request, $id);
            abort_unless($case->source === 'whatsapp', 422, 'Esta conversación no pertenece a WhatsApp.');
            $existing = $case->messages()->where('whatsapp_send_key', $data['request_id'])->first();
            if ($existing) {
                abort_unless($existing->text === $text && ($existing->payload['upload_hash'] ?? null) === $imageHash,
                    409, 'Esta solicitud ya se usó para otro mensaje.');
                return [$existing, null];
            }

            abort_unless(($case->agencia_id || $isAdmin) && $case->mode === 'manual' && $case->status !== 'resolved', 422,
                'Activa la atención manual para responder.');
            abort_unless($whatsapp->isConfigured(), 503, 'Falta configurar el token de envío de WhatsApp de prueba.');
            abort_unless($case->whatsapp_phone_id === $whatsapp->phoneId() && $case->whatsapp_recipient &&
                $case->whatsapp_last_inbound > now()->timestamp - 86400, 422,
                'Pide un mensaje nuevo al número de prueba para abrir la ventana de respuesta de WhatsApp.');

            abort_if($imageHash !== null && !SupportMessage::hasPayloadColumn(), 503, 'El historial de imágenes todavía no está disponible.');
            $reply = $case->messages()->create([
                'author' => 'agent',
                'text' => $text,
                'user_id' => $request->user()->id,
                'whatsapp_send_key' => $data['request_id'],
                'whatsapp_state' => 'sending',
            ] + ($imageHash !== null ? ['payload' => ['upload_hash' => $imageHash]] : []));
            $case->touch();

            return [$reply, $case->whatsapp_recipient];
        }, 3);

        if ($recipient === null) {
            return $this->message($reply, true);
        }

        [$state, $messageId, $diagnostic, $mediaId] = $image
            ? $whatsapp->sendUploadedImage($recipient, $text, $image, $mime)
            : $whatsapp->send($recipient, $text) + [3 => null];
        $branch = DB::transaction(function () use ($id, $reply, $state, $messageId, $mediaId, $mime) {
            $case = SupportCase::lockForUpdate()->findOrFail($id);
            $reply->whatsapp_state = $state;
            $reply->whatsapp_message_id = $messageId;
            if ($mediaId !== null) {
                $reply->payload = $reply->payload + ['media' => ['id' => $mediaId, 'mime' => $mime, 'kind' => 'image']];
            }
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
        $realtime->notify([['id' => $id, 'branch' => $branch, 'message_ids' => [$reply->id]]]);

        $result = $this->message($reply, true);
        if ($state === 'failed') {
            $code = $diagnostic['code'] ?? null;
            $hint = match ($code) {
                190 => 'Meta rechazó el token de acceso. Revisa si sigue vigente y pertenece a la app de prueba.',
                10, 200, 131005 => 'Meta rechazó los permisos de envío. Revisa whatsapp_business_messaging para el número de prueba.',
                131047 => 'La ventana de respuesta se cerró. Envía un mensaje nuevo desde el celular al número de prueba.',
                default => 'Meta rechazó el envío. Revisa la configuración de WhatsApp de prueba.',
            };
            if (($diagnostic['stage'] ?? null) === 'upload' && $code !== 190) {
                $hint = 'WhatsApp no pudo cargar la imagen. Vuelve a intentarlo.';
            }
            $result['whatsapp_error'] = $code === null ? $hint : $hint . " Código de Meta $code.";
        }

        return response()->json($result, 201);
    }

    public function update(Request $request, int $id, SupportRealtime $realtime)
    {
        $data = $request->validate(['action' => 'required|in:manual,bot,resolve,reopen']);
        $isAdmin = $this->isAdmin($request);
        $change = DB::transaction(function () use ($request, $id, $data, $isAdmin) {
            $case = $this->lockedCase($request, $id);
            $action = $data['action'];
            if ($action === 'bot') {
                abort_if($case->is_vendor, 422, 'El bot está desactivado permanentemente para chats de vendedores.');
                abort_if($case->source === 'messenger' && !$this->botEnabled($case), 422, 'Activa Messenger en Control de IA.');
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
            if (($case->isDirty('mode') || ($action === 'manual' && $wasPendingUnassigned)) && in_array($case->source, ['whatsapp', 'messenger'], true)) {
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
                $message = $case->messages()->create(['user_id' => $request->user()->id, 'author' => 'system', 'text' => $labels[$action]]);
                return ['id' => $id, 'branch' => $case->agencia_id, 'message_ids' => [$message->id]];
            }
        });

        if ($change) {
            $realtime->notify([$change]);
        }

        return $this->show($request, $id);
    }

    public function assign(Request $request, int $id, SupportRealtime $realtime)
    {
        abort_unless($this->isAdmin($request), 403);
        $data = $request->validate([
            'agencia_id' => ['required', 'integer', Rule::exists('agencias', 'id')->where('status', 'ACTIVO')],
        ]);
        $change = DB::transaction(function () use ($request, $id, $data) {
            $case = $this->lockedCase($request, $id);
            abort_if($case->is_vendor, 422, 'Los chats de vendedores son exclusivos de Administración.');
            if ((int) $case->agencia_id === (int) $data['agencia_id']) {
                return;
            }
            $previous = $case->agencia_id;
            $case->update(['agencia_id' => $data['agencia_id'], 'mode' => 'manual']);
            $message = $case->messages()->create([
                'user_id' => $request->user()->id,
                'author' => 'system',
                'text' => 'Sucursal de atención actualizada.',
            ]);
            return ['id' => $id, 'branch' => $case->agencia_id, 'previous_branch' => $previous, 'message_ids' => [$message->id]];
        });

        if ($change) {
            $realtime->notify([$change]);
        }

        return $this->show($request, $id);
    }

    public function updateTags(Request $request, int $id, SupportRealtime $realtime)
    {
        abort_unless(SupportCase::hasCustomerTagsColumn(), 503, 'Falta aplicar la migración de etiquetas de clientes.');

        $data = $request->validate([
            'tags' => ['present', 'array', 'max:5'],
            'tags.*' => ['string', Rule::in(SupportCase::CUSTOMER_TAGS)],
        ]);
        $nextTags = array_values(array_intersect(SupportCase::CUSTOMER_TAGS, $data['tags']));

        $change = DB::transaction(function () use ($request, $id, $nextTags) {
            $case = $this->lockedCase($request, $id);
            abort_if($case->is_vendor, 422, 'Las etiquetas de compra aplican solo a clientes.');
            if ($case->normalizedTags() === $nextTags) {
                return null;
            }
            $case->timestamps = false;
            $case->customer_tags = $nextTags ?: null;
            $case->save();

            return ['id' => $id, 'branch' => $case->agencia_id];
        });

        if ($change) {
            $realtime->notify([$change]);
        }

        return $this->show($request, $id);
    }

    public function destroy(Request $request, int $id, SupportRealtime $realtime)
    {
        abort_unless($this->isAdmin($request), 403);

        [$branch, $messenger] = DB::transaction(function () use ($request, $id) {
            $case = $this->lockedCase($request, $id);
            $branch = $case->agencia_id;
            $case->delete();

            return [$branch === null ? null : (int) $branch, $case->source === 'messenger'];
        }, 3);
        if ($messenger) {
            Storage::disk('local')->deleteDirectory("messenger/{$id}");
        }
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

    private function inboxRelations(bool $withOrderItems = false): array
    {
        $relations = [
            'agencia:id,nombre,direccion',
            $withOrderItems ? 'order.items' : 'order:id,order_number,total',
            'lastMessage',
        ];
        if (\Illuminate\Support\Facades\Schema::hasTable('vendedors')) {
            $relations[] = \Illuminate\Support\Facades\Schema::hasTable('clients')
                ? 'vendedor.client:id,nombreRazonSocial'
                : 'vendedor:id,nombre,celular,client_id';
        }

        return $relations;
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

        if (isset($payload['messenger_state']) && preg_match('/\Amessenger-[a-f0-9-]{36}\z/', $mediaId)) {
            $disk = Storage::disk('local');
            $path = "messenger/{$caseId}/{$mediaId}";
            abort_unless($disk->exists($path), 404);
            return $disk->response($path, 'imagen', [
                'Content-Type' => $payload['media']['mime'],
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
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

}
