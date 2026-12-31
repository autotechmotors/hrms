<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('out_door_sync_failures')) {
            return;
        }

        Schema::create('out_door_sync_failures', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id')->index();
            $table->unsignedBigInteger('device_id')->nullable()->index();
            $table->unsignedBigInteger('gate_pass_id')->nullable()->index();
            $table->string('trigger_source', 32)->default('scheduler');
            $table->string('previous_status', 16)->nullable();
            $table->string('desired_status', 16)->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->text('failure_reason')->nullable();
            $table->timestamp('next_retry_at')->nullable()->index();
            $table->timestamps();
            $table->unique(['employee_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('out_door_sync_failures');
    }
};
