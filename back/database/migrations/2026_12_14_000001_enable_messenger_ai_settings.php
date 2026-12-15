<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('whatsapp_ai_settings', function (Blueprint $table) {
            $table->boolean('messenger_enabled')->default(false);
            $table->boolean('messenger_profiles')->default(false);
        });
        Schema::table('support_cases', function (Blueprint $table) {
            $table->text('messenger_avatar')->nullable();
            $table->timestamp('messenger_profile_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('support_cases', fn (Blueprint $table) => $table->dropColumn(['messenger_avatar', 'messenger_profile_checked_at']));
        Schema::table('whatsapp_ai_settings', fn (Blueprint $table) => $table->dropColumn(['messenger_enabled', 'messenger_profiles']));
    }
};
