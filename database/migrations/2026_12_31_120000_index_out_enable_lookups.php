<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->index(['is_blocked', 'out_door_closed'], 'employees_out_door_lookup');
            $table->index(['is_blocked', 'out_lock_enforced'], 'employees_out_lock_lookup');
        });

        Schema::table('gate_passes', function (Blueprint $table): void {
            $table->index(['status', 'date', 'expires_at'], 'gate_passes_open_window');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropIndex('employees_out_door_lookup');
            $table->dropIndex('employees_out_lock_lookup');
        });

        Schema::table('gate_passes', function (Blueprint $table): void {
            $table->dropIndex('gate_passes_open_window');
        });
    }
};
