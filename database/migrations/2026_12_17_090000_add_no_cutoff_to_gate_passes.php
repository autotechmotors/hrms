<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('gate_passes', 'no_cutoff')) {
            Schema::table('gate_passes', function (Blueprint $table) {
                $table->boolean('no_cutoff')->default(false)->after('work_type');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('gate_passes', 'no_cutoff')) {
            Schema::table('gate_passes', function (Blueprint $table) {
                $table->dropColumn('no_cutoff');
            });
        }
    }
};
