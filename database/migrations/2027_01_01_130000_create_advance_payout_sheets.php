<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('advance_payout_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_bank_account_id')->nullable()->constrained('company_bank_accounts')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('from_on');
            $table->date('to_on');
            $table->unsignedInteger('kotak_count')->default(0);
            $table->unsignedInteger('other_count')->default(0);
            $table->unsignedInteger('missing_count')->default(0);
            $table->decimal('kotak_amount', 12, 2)->default(0);
            $table->decimal('other_amount', 12, 2)->default(0);
            $table->timestamp('generated_at');
            $table->timestamps();
        });

        Schema::create('advance_payout_sheet_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('advance_payout_sheet_id')->constrained('advance_payout_sheets')->cascadeOnDelete();
            $table->foreignId('advance_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('bucket', 16);
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique('advance_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advance_payout_sheet_lines');
        Schema::dropIfExists('advance_payout_sheets');
    }
};
