<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupportCase extends Model
{
    protected $fillable = ['agencia_id', 'order_id', 'customer_name', 'source', 'status', 'mode'];
    protected $casts = [
        'messenger_recipient' => 'encrypted',
        'whatsapp_recipient' => 'encrypted',
        'whatsapp_last_inbound' => 'integer',
        'whatsapp_context' => 'encrypted:array',
        'whatsapp_context_expires_at' => 'datetime',
    ];
    protected $hidden = ['messenger_thread_key', 'messenger_recipient', 'whatsapp_thread_key', 'whatsapp_recipient', 'whatsapp_phone_id', 'whatsapp_context'];

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ((int) $user->id === 1) {
            return $query;
        }

        return $user->agencia_id
            ? $query->where('agencia_id', $user->agencia_id)
            : $query->whereRaw('1 = 0');
    }

    public function agencia(): BelongsTo
    {
        return $this->belongsTo(Agencia::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class);
    }

    public function lastMessage(): HasOne
    {
        return $this->hasOne(SupportMessage::class)->latestOfMany();
    }
}
