<?php

namespace App\Services;

use App\Models\SupportCase;
use App\Models\SupportMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class SupportRealtime
{
    use PresentsSupportInbox;

    public function ticket(User $user): ?string
    {
        $secret = (string) config('services.support_realtime.secret');
        $room = (int) $user->id === 1 ? 'admins' : 'branch:' . (int) $user->agencia_id;
        if ($secret === '' || $room === 'branch:0') {
            return null;
        }

        $body = rtrim(strtr(base64_encode(json_encode([
            'room' => $room,
            'exp' => now()->timestamp + 120,
        ], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $body . '.' . hash_hmac('sha256', 'support-ticket:' . $body, $secret);
    }

    public function notify(array $cases): void
    {
        $secret = (string) config('services.support_realtime.secret');
        $url = rtrim((string) config('services.support_realtime.url'), '/');
        if ($cases === [] || $secret === '' || $url === '') {
            return;
        }

        try {
            foreach (array_chunk($cases, 25) as $batch) {
                $this->publish($url, $secret, $batch);
            }
        } catch (ConnectionException) {
            // La bandeja se sincroniza al reconectar y conserva la actualización manual.
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function publish(string $url, string $secret, array $changes): void
    {
        $relations = ['agencia:id,nombre,direccion', 'order:id,order_number,total', 'lastMessage'];
        if (\Illuminate\Support\Facades\Schema::hasTable('vendedors')) {
            $relations[] = \Illuminate\Support\Facades\Schema::hasTable('clients')
                ? 'vendedor.client:id,nombreRazonSocial'
                : 'vendedor:id,nombre,celular,client_id';
        }
        $snapshots = SupportCase::with($relations)
            ->whereKey(array_column($changes, 'id'))->get()->keyBy('id');
        $messageIds = array_merge(...array_map(fn ($change) => $change['message_ids'] ?? [], $changes));
        $messages = SupportMessage::with('operator:id,name')->whereKey($messageIds)->get()->groupBy('support_case_id');
        $rooms = [];
        $cases = [];
        foreach ($changes as $change) {
            $id = (int) $change['id'];
            $case = $snapshots->get($id);
            $branch = $case ? $case->agencia_id : $change['branch'];
            $branch = $branch === null ? null : (int) $branch;
            $previous = $change['previous_branch'] ?? $change['branch'];
            $cases[] = ['id' => $id, 'branch' => $branch];
            $update = ['id' => $id, 'case' => $case ? $this->present($case) : null,
                'messages' => ($messages->get($id) ?? collect())->map(fn ($message) => $this->message($message))->values()->all()];
            $rooms['admins'][] = $update;
            if ($branch !== null) {
                $rooms['branch:' . $branch][] = $update;
            }
            if ($previous !== null && (int) $previous !== $branch) {
                $rooms['branch:' . (int) $previous][] = ['id' => $id, 'case' => null, 'messages' => []];
            }
        }

        $updates = [];
        foreach ($rooms as $room => $changesForRoom) {
            $query = SupportCase::query();
            if ($room !== 'admins') {
                $query->where('agencia_id', (int) substr($room, 7));
            }
            $updates[$room] = ['changes' => $changesForRoom, 'summary' => $this->summary($query)];
        }

        Http::withToken($secret)->connectTimeout(0.4)->timeout(0.8)->post($url . '/support/notify', compact('cases', 'updates'));
    }

    public function summary(Builder $base): array
    {
        if (SupportVendorDirectory::hasVendorColumn()) {
            $base = (clone $base)->where('is_vendor', false);
        }

        $selectCols = ['id', 'customer_name', 'source', 'status', 'mode', 'updated_at'];
        if (SupportCase::hasCustomerTagsColumn()) {
            $selectCols[] = 'customer_tags';
        }

        $newCases = (clone $base)
            ->where('status', 'pending')
            ->where('mode', 'manual')
            ->with('lastMessage')
            ->orderByDesc('updated_at')
            ->limit(25)
            ->get($selectCols);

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
            ->get($selectCols);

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

        return [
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
        ];
    }

}
