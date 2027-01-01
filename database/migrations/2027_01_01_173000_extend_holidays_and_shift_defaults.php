<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('company_settings')) {
            Schema::table('company_settings', function (Blueprint $table): void {
                if (! Schema::hasColumn('company_settings', 'holiday_day_start')) {
                    $table->time('holiday_day_start')->default('08:00:00');
                }
                if (! Schema::hasColumn('company_settings', 'holiday_day_end')) {
                    $table->time('holiday_day_end')->default('19:00:00');
                }
                if (! Schema::hasColumn('company_settings', 'holiday_night_start')) {
                    $table->time('holiday_night_start')->default('20:00:00');
                }
                if (! Schema::hasColumn('company_settings', 'holiday_night_end')) {
                    $table->time('holiday_night_end')->default('07:00:00');
                }
            });

            DB::table('company_settings')
                ->whereNull('holiday_day_start')
                ->update([
                    'holiday_day_start' => '08:00:00',
                    'holiday_day_end' => '19:00:00',
                    'holiday_night_start' => '20:00:00',
                    'holiday_night_end' => '07:00:00',
                ]);
        }

        if (Schema::hasTable('holidays')) {
            // Add non-unique index on (company_id, holiday_date) first so MySQL foreign key on company_id stays indexed.
            $existingIndexes = collect(Schema::getIndexes('holidays'))->pluck('name')->all();
            Schema::table('holidays', function (Blueprint $table) use ($existingIndexes): void {
                if (! in_array('holidays_company_date_idx', $existingIndexes, true)) {
                    $table->index(['company_id', 'holiday_date'], 'holidays_company_date_idx');
                }
                if (in_array('holidays_company_id_holiday_date_unique', $existingIndexes, true)) {
                    $table->dropUnique('holidays_company_id_holiday_date_unique');
                }
                if (! Schema::hasColumn('holidays', 'duration_type')) {
                    $table->string('duration_type', 20)->default('full_day')->after('kind');
                }
                if (! Schema::hasColumn('holidays', 'shift_kind')) {
                    $table->string('shift_kind', 20)->default('all')->after('duration_type');
                }
                if (! Schema::hasColumn('holidays', 'start_time')) {
                    $table->time('start_time')->nullable()->after('shift_kind');
                }
                if (! Schema::hasColumn('holidays', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
                if (! Schema::hasColumn('holidays', 'department_ids')) {
                    $table->json('department_ids')->nullable()->after('end_time');
                }
                if (! Schema::hasColumn('holidays', 'role_ids')) {
                    $table->json('role_ids')->nullable()->after('department_ids');
                }
                if (! Schema::hasColumn('holidays', 'employee_ids')) {
                    $table->json('employee_ids')->nullable()->after('role_ids');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('holidays')) {
            $dropCols = array_values(array_filter([
                'duration_type',
                'shift_kind',
                'start_time',
                'end_time',
                'department_ids',
                'role_ids',
                'employee_ids',
            ], fn (string $col) => Schema::hasColumn('holidays', $col)));

            if ($dropCols !== []) {
                Schema::table('holidays', function (Blueprint $table) use ($dropCols): void {
                    $table->dropColumn($dropCols);
                });
            }
        }

        if (Schema::hasTable('company_settings')) {
            $dropCols = array_values(array_filter([
                'holiday_day_start',
                'holiday_day_end',
                'holiday_night_start',
                'holiday_night_end',
            ], fn (string $col) => Schema::hasColumn('company_settings', $col)));

            if ($dropCols !== []) {
                Schema::table('company_settings', function (Blueprint $table) use ($dropCols): void {
                    $table->dropColumn($dropCols);
                });
            }
        }
    }
};
