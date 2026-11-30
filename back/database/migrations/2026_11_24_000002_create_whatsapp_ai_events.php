<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->string('whatsapp_event_key', 64)->nullable()->unique();
        });
        Schema::table('whatsapp_ai_settings', function (Blueprint $table) {
            $table->string('fallback_model', 90)->default('');
            $table->boolean('contingency')->default(false);
        });
        Schema::create('whatsapp_ai_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('case_id')->constrained('support_cases')->cascadeOnDelete();
            $table->foreignId('message_id')->unique()->constrained('support_messages')->cascadeOnDelete();
            $table->string('state', 24)->index();
            $table->text('payload')->nullable();
            $table->text('plan')->nullable();
            $table->string('context_hash', 64)->nullable();
            $table->string('lease_hash', 64)->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->string('error', 48)->nullable();
            $table->timestamps();
        });
        Schema::create('whatsapp_ai_nonces', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestamp('expires_at')->index();
        });
        Schema::create('whatsapp_ai_calls', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('event_id')->nullable()->index();
            $table->string('day', 10)->index();
            $table->unsignedInteger('reserved');
            $table->boolean('reported')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table) {
            $table->dropColumn('whatsapp_event_key');
        });
        Schema::dropIfExists('whatsapp_ai_calls');
        Schema::dropIfExists('whatsapp_ai_nonces');
        Schema::dropIfExists('whatsapp_ai_events');
        Schema::table('whatsapp_ai_settings', function (Blueprint $table) {
            $table->dropColumn(['fallback_model', 'contingency']);
        });
    }
};
