<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('whatsapp_ai_settings', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('enabled');
            $table->string('model', 90);
            $table->unsignedInteger('daily_limit');
        });
        Schema::create('whatsapp_ai_examples', function (Blueprint $table) {
            $table->id();
            $table->string('question_hash', 64)->unique();
            $table->string('example', 160);
            $table->string('topic', 32);
            $table->boolean('approved')->default(false)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_ai_examples');
        Schema::dropIfExists('whatsapp_ai_settings');
    }
};
