<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sender_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('title', 160);
            $table->text('body');
            $table->string('priority', 20)->default('important');
            $table->string('target_type', 24)->default('all_team');
            $table->string('target_summary', 255)->default('');
            $table->json('target_meta')->nullable();
            $table->boolean('is_pinned')->default(false);
            $table->timestamps();

            $table->index(['company_id', 'created_at']);
            $table->index(['sender_user_id', 'created_at']);
        });

        Schema::create('employee_note_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_note_id')->constrained('employee_notes')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('recipient_kind', 20)->default('target');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_note_id', 'user_id']);
            $table->index(['user_id', 'read_at']);
        });

        // Ensure existing roles in live databases receive the Employee Notes permission automatically.
        $now = now();
        $permId = DB::table('permissions')->where('slug', 'employee_notes.view')->value('id');
        if (! $permId) {
            $permId = DB::table('permissions')->insertGetId([
                'group' => 'employee_notes',
                'name' => 'Employee Notes — View',
                'slug' => 'employee_notes.view',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleIds = DB::table('roles')->pluck('id');
        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->updateOrInsert([
                'role_id' => $roleId,
                'permission_id' => $permId,
            ]);
        }
    }

    public function down(): void
    {
        $permId = DB::table('permissions')->where('slug', 'employee_notes.view')->value('id');
        if ($permId) {
            DB::table('role_permissions')->where('permission_id', $permId)->delete();
            DB::table('permissions')->where('id', $permId)->delete();
        }

        Schema::dropIfExists('employee_note_recipients');
        Schema::dropIfExists('employee_notes');
    }
};
