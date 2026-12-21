<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advance_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advance_id')->constrained('advances')->cascadeOnDelete();
            $table->foreignId('salary_sheet_id')->constrained('salary_sheets')->cascadeOnDelete();
            $table->foreignId('salary_sheet_line_id')->nullable()->constrained('salary_sheet_lines')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->decimal('opening_balance', 12, 2);
            $table->decimal('default_amount', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->decimal('closing_balance', 12, 2);
            $table->string('reason', 500)->nullable();
            $table->string('status', 20)->default('planned');
            $table->foreignId('edited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
            $table->unique(['advance_id', 'salary_sheet_id']);
            $table->index(['employee_id', 'status']);
        });

        Schema::create('advance_recovery_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advance_id')->constrained('advances')->cascadeOnDelete();
            $table->foreignId('advance_recovery_id')->nullable()->constrained('advance_recoveries')->nullOnDelete();
            $table->foreignId('salary_sheet_id')->nullable()->constrained('salary_sheets')->nullOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('event', 40);
            $table->decimal('old_amount', 12, 2)->nullable();
            $table->decimal('new_amount', 12, 2)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['employee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_recovery_events');
        Schema::dropIfExists('advance_recoveries');
    }
};
