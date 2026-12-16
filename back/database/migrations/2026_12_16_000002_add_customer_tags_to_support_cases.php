<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('support_cases')) {
            return;
        }

        Schema::table('support_cases', function (Blueprint $table) {
            if (!Schema::hasColumn('support_cases', 'customer_tags')) {
                $table->text('customer_tags')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('support_cases')) {
            return;
        }

        Schema::table('support_cases', function (Blueprint $table) {
            if (Schema::hasColumn('support_cases', 'customer_tags')) {
                $table->dropColumn('customer_tags');
            }
        });
    }
};
