<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_rents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('monthly_amount', 12, 2);
            $table->string('effective_month', 7);
            $table->date('effective_from');
            $table->string('note', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'effective_month', 'id'], 'emp_rents_emp_month_id_idx');
        });

        Schema::create('salary_sheet_rents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('salary_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('salary_sheet_line_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->string('rent_month', 7);
            $table->decimal('monthly_rate', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->string('status', 20)->default('planned');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'rent_month', 'status'], 'ss_rents_emp_month_status_idx');
            $table->index(['salary_sheet_id', 'employee_id', 'status'], 'ss_rents_sheet_emp_status_idx');
        });

        Schema::table('salary_sheet_lines', function (Blueprint $table) {
            $table->decimal('rent', 12, 2)->default(0)->after('earned');
        });
    }

    public function down(): void
    {
        Schema::table('salary_sheet_lines', function (Blueprint $table) {
            $table->dropColumn('rent');
        });
        Schema::dropIfExists('salary_sheet_rents');
        Schema::dropIfExists('employee_rents');
    }
};
