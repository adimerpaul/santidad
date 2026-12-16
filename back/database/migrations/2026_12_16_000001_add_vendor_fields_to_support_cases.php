<?php

use App\Services\SupportVendorDirectory;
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
            if (!Schema::hasColumn('support_cases', 'is_vendor')) {
                $table->boolean('is_vendor')->default(false)->index();
            }
            if (!Schema::hasColumn('support_cases', 'vendedor_id')) {
                $col = $table->unsignedBigInteger('vendedor_id')->nullable()->index();
                if (Schema::hasTable('vendedors')) {
                    $table->foreign('vendedor_id')->references('id')->on('vendedors')->nullOnDelete();
                }
            }
        });

        app(SupportVendorDirectory::class)->backfillExistingCases();
    }

    public function down(): void
    {
        if (!Schema::hasTable('support_cases')) {
            return;
        }

        Schema::table('support_cases', function (Blueprint $table) {
            if (Schema::hasColumn('support_cases', 'vendedor_id')) {
                if (Schema::hasTable('vendedors')) {
                    try {
                        $table->dropForeign(['vendedor_id']);
                    } catch (\Throwable) {
                    }
                }
                $table->dropColumn('vendedor_id');
            }
            if (Schema::hasColumn('support_cases', 'is_vendor')) {
                $table->dropColumn('is_vendor');
            }
        });
    }
};
