<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('route_name', 150)->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->index(['company_id', 'created_at', 'id']);
            $table->index(['employee_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['route_name', 'created_at']);
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            foreach (['company_id', 'employee_id', 'user_id', 'route_name', 'event'] as $key) {
                $table->dropIndex($key === 'company_id' ? [$key, 'created_at', 'id'] : [$key, 'created_at']);
            }
            $table->dropColumn(['route_name', 'employee_id']);
        });
    }
};
