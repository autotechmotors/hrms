<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('company_settings', 'hikvision_public_ips')) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table): void {
            $table->json('hikvision_public_ips')->nullable()->after('out_lock_paused');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('company_settings', 'hikvision_public_ips')) {
            return;
        }

        Schema::table('company_settings', function (Blueprint $table): void {
            $table->dropColumn('hikvision_public_ips');
        });
    }
};
