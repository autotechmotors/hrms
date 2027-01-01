<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('salary_sheet_drafts')) {
            Schema::create('salary_sheet_drafts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
                $table->date('starts_on');
                $table->date('ends_on');
                $table->decimal('piece_amount', 12, 2)->nullable();
                $table->decimal('advance_deduction', 12, 2)->nullable();
                $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('edited_at')->nullable();
                $table->timestamps();

                $table->unique(['company_id', 'employee_id', 'starts_on', 'ends_on'], 'sg_draft_emp_period_uq');
                $table->index(['company_id', 'starts_on', 'ends_on'], 'sg_draft_company_dates_idx');
            });
        }

        if (! Schema::hasTable('salary_sheet_draft_events')) {
            Schema::create('salary_sheet_draft_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('salary_sheet_draft_id')->nullable()->constrained('salary_sheet_drafts')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained()->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
                $table->date('starts_on');
                $table->date('ends_on');
                $table->decimal('old_deduction', 12, 2)->nullable();
                $table->decimal('new_deduction', 12, 2)->nullable();
                $table->decimal('old_piece_amount', 12, 2)->nullable();
                $table->decimal('new_piece_amount', 12, 2)->nullable();
                $table->string('note', 255)->nullable();
                $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['employee_id', 'starts_on', 'ends_on'], 'sg_draft_evt_emp_dates_idx');
            });
        }

        $now = now();
        $this->ensurePermissionAndAttach('salary.draft', 'Hours & pay / Salary sheets — Edit & Save Deductions / Piece Drafts', 'Hours & pay / Salary sheets', [
            'super-admin', 'hr-admin', 'payroll-admin', 'accounts', 'manager', 'head', 'director',
        ], $now);

        $this->attachExisting('accounts', [
            'salary.view', 'salary.manage', 'advances.manage',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('salary_sheet_draft_events');
        Schema::dropIfExists('salary_sheet_drafts');
    }

    /**
     * @param  list<string>  $roleSlugs
     */
    private function ensurePermissionAndAttach(string $slug, string $name, string $group, array $roleSlugs, $now): void
    {
        $perm = DB::table('permissions')->where('slug', $slug)->first();
        if (! $perm) {
            $permId = DB::table('permissions')->insertGetId([
                'slug' => $slug,
                'name' => $name,
                'group' => $group,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $permId = (int) $perm->id;
        }

        $roleIds = DB::table('roles')->whereIn('slug', $roleSlugs)->pluck('id');
        foreach ($roleIds as $roleId) {
            $exists = DB::table('role_permissions')
                ->where('role_id', $roleId)
                ->where('permission_id', $permId)
                ->exists();
            if (! $exists) {
                DB::table('role_permissions')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $permId,
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $permSlugs
     */
    private function attachExisting(string $roleSlug, array $permSlugs): void
    {
        $role = DB::table('roles')->where('slug', $roleSlug)->first();
        if (! $role) {
            return;
        }

        $permIds = DB::table('permissions')->whereIn('slug', $permSlugs)->pluck('id');
        foreach ($permIds as $permId) {
            $exists = DB::table('role_permissions')
                ->where('role_id', $role->id)
                ->where('permission_id', $permId)
                ->exists();
            if (! $exists) {
                DB::table('role_permissions')->insert([
                    'role_id' => $role->id,
                    'permission_id' => $permId,
                ]);
            }
        }
    }
};
