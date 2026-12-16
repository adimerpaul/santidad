<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupportCase extends Model
{
    public const CUSTOMER_TAGS = ['compro', 'encomienda'];

    protected $fillable = ['agencia_id', 'order_id', 'vendedor_id', 'is_vendor', 'customer_tags', 'customer_name', 'source', 'status', 'mode'];
    protected $casts = [
        'is_vendor' => 'boolean',
        'customer_tags' => 'array',
        'messenger_recipient' => 'encrypted',
        'whatsapp_recipient' => 'encrypted',
        'whatsapp_last_inbound' => 'integer',
        'whatsapp_context' => 'encrypted:array',
        'whatsapp_context_expires_at' => 'datetime',
    ];
    protected $hidden = ['messenger_thread_key', 'messenger_recipient', 'whatsapp_thread_key', 'whatsapp_recipient', 'whatsapp_phone_id', 'whatsapp_context'];

    public static function hasCustomerTagsColumn(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasTable('support_cases')
            && \Illuminate\Support\Facades\Schema::hasColumn('support_cases', 'customer_tags');
    }

    public function normalizedTags(): array
    {
        $raw = is_array($this->customer_tags ?? null) ? $this->customer_tags : [];

        return array_values(array_intersect(self::CUSTOMER_TAGS, $raw));
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ((int) $user->id === 1) {
            return $query;
        }

        if (!$user->agencia_id) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('agencia_id', $user->agencia_id);
        if (\App\Services\SupportVendorDirectory::hasVendorColumn()) {
            $query->where('is_vendor', false);
        }

        return $query;
    }

    public function agencia(): BelongsTo
    {
        return $this->belongsTo(Agencia::class);
    }

    public function vendedor(): BelongsTo
    {
        return $this->belongsTo(Vendedor::class);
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
