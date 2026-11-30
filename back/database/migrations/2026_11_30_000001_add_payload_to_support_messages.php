<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('support_messages', 'payload')) {
            Schema::table('support_messages', function (Blueprint $table) {
                $table->text('payload')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('support_messages', 'payload')) {
            Schema::table('support_messages', function (Blueprint $table) {
                $table->dropColumn('payload');
            });
        }
    }
};
