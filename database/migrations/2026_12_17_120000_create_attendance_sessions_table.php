<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_sessions')) {
            return;
        }

        Schema::create('attendance_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            // work_date is always the calendar date of in_at. The OUT date never decides it.
            $table->date('work_date');
            $table->dateTime('in_at');
            $table->dateTime('out_at')->nullable();
            $table->unsignedInteger('minutes')->default(0);
            $table->string('source', 12)->default('device');
            $table->unsignedBigInteger('in_punch_id')->nullable();
            $table->unsignedBigInteger('out_punch_id')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'in_at']);
            $table->index(['employee_id', 'work_date']);
            $table->index(['work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_sessions');
    }
};
