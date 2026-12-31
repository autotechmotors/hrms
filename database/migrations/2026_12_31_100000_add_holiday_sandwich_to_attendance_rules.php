<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_rules', 'holiday_sandwich_enabled')) {
            Schema::table('attendance_rules', function (Blueprint $table): void {
                $table->boolean('holiday_sandwich_enabled')->default(true)->after('mark_absent_without_punch');
            });

            DB::table('attendance_rules')->update(['holiday_sandwich_enabled' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendance_rules', 'holiday_sandwich_enabled')) {
            Schema::table('attendance_rules', function (Blueprint $table): void {
                $table->dropColumn('holiday_sandwich_enabled');
            });
        }
    }
};
