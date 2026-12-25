<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payment_batches', 'salary_sheet_ids')) {
            Schema::table('payment_batches', function (Blueprint $table) {
                $table->json('salary_sheet_ids')->nullable()->after('salary_sheet_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payment_batches', 'salary_sheet_ids')) {
            Schema::table('payment_batches', function (Blueprint $table) {
                $table->dropColumn('salary_sheet_ids');
            });
        }
    }
};
