<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_cases', function (Blueprint $table) {
            $table->char('messenger_thread_key', 64)->nullable()->unique();
            $table->text('messenger_recipient')->nullable();
        });

        Schema::table('support_messages', function (Blueprint $table) {
            $table->char('messenger_event_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->dropUnique(['messenger_event_key']);
            $table->dropColumn('messenger_event_key');
        });

        Schema::table('support_cases', function (Blueprint $table) {
            $table->dropUnique(['messenger_thread_key']);
            $table->dropColumn(['messenger_thread_key', 'messenger_recipient']);
        });
    }
};
