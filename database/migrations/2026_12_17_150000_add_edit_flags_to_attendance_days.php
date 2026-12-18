<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_days', function (Blueprint $table): void {
            // Which of the two times a person typed in by hand. Both false on a manual day means both were typed.
            $table->boolean('in_edited')->default(false)->after('source');
            $table->boolean('out_edited')->default(false)->after('in_edited');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_days', function (Blueprint $table): void {
            $table->dropColumn(['in_edited', 'out_edited']);
        });
    }
};
