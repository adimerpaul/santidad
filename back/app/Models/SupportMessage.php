<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

class SupportMessage extends Model
{
    public const UPDATED_AT = null;
    private static ?bool $payloadColumnPresent = null;

    protected $fillable = ['user_id', 'author', 'text', 'whatsapp_send_key', 'whatsapp_state', 'payload'];

    protected $casts = [
        'payload' => 'array',
    ];

    public static function hasPayloadColumn(): bool
    {
        if (app()->environment('testing')) {
            return Schema::hasColumn('support_messages', 'payload');
        }

        return self::$payloadColumnPresent ??= Schema::hasColumn('support_messages', 'payload');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
