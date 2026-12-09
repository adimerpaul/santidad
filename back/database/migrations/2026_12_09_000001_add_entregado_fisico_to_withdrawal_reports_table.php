<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('withdrawal_reports', 'entregado_fisico')) {
            Schema::table('withdrawal_reports', function (Blueprint $table) {
                $table->boolean('entregado_fisico')->default(false)->after('estado');
                $table->timestamp('entregado_fisico_at')->nullable()->after('entregado_fisico');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('withdrawal_reports', 'entregado_fisico')) {
            Schema::table('withdrawal_reports', function (Blueprint $table) {
                $table->dropColumn(['entregado_fisico', 'entregado_fisico_at']);
            });
        }
    }
};
