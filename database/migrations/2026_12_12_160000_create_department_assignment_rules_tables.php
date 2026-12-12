<?php

use App\Models\Company;
use App\Services\Employees\DepartmentAssignmentService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('department_assignment_rules')) {
            Schema::create('department_assignment_rules', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('department_id')->constrained()->cascadeOnDelete();
                $table->string('prefix', 20)->default('');
                $table->string('code_pattern', 40);
                $table->unsignedSmallInteger('priority')->default(100);
                $table->boolean('is_active')->default(true);
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'prefix', 'code_pattern'], 'dept_rules_company_prefix_pattern_unique');
                $table->index(['company_id', 'is_active', 'priority'], 'dept_rules_company_active_priority_idx');
            });
        }

        if (Schema::hasTable('company_settings')) {
            Schema::table('company_settings', function (Blueprint $table): void {
                if (! Schema::hasColumn('company_settings', 'default_department_id')) {
                    $table->foreignId('default_department_id')->nullable()->after('out_lock_paused')->constrained('departments')->nullOnDelete();
                }
                if (! Schema::hasColumn('company_settings', 'auto_assign_department_on_create')) {
                    $table->boolean('auto_assign_department_on_create')->default(true)->after('default_department_id');
                }
                if (! Schema::hasColumn('company_settings', 'auto_assign_department_on_code_update')) {
                    $table->boolean('auto_assign_department_on_code_update')->default(true)->after('auto_assign_department_on_create');
                }
            });
        }

        if (Schema::hasTable('employees') && ! Schema::hasColumn('employees', 'department_manually_assigned')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->boolean('department_manually_assigned')->default(false)->after('department_id');
            });
        }

        // Seed default rules & General fallback only for already-populated databases (never interferes with empty RefreshDatabase tests).
        if (Schema::hasTable('companies') && Company::query()->exists()) {
            $service = app(DepartmentAssignmentService::class);
            Company::query()->orderBy('id')->each(function (Company $company) use ($service): void {
                $service->bootstrapDefaultsForCompany((int) $company->id);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'department_manually_assigned')) {
            Schema::table('employees', function (Blueprint $table): void {
                $table->dropColumn('department_manually_assigned');
            });
        }

        if (Schema::hasTable('company_settings')) {
            Schema::table('company_settings', function (Blueprint $table): void {
                if (Schema::hasColumn('company_settings', 'auto_assign_department_on_code_update')) {
                    $table->dropColumn('auto_assign_department_on_code_update');
                }
                if (Schema::hasColumn('company_settings', 'auto_assign_department_on_create')) {
                    $table->dropColumn('auto_assign_department_on_create');
                }
                if (Schema::hasColumn('company_settings', 'default_department_id')) {
                    $table->dropConstrainedForeignId('default_department_id');
                }
            });
        }

        Schema::dropIfExists('department_assignment_rules');
    }
};
