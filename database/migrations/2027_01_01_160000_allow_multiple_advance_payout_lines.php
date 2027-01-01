<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('advance_payout_sheet_lines')) {
            return;
        }

        // Create a non-unique supporting index first so MySQL foreign keys on `advance_id`
        // keep a valid index when dropping the single-batch unique constraint.
        Schema::table('advance_payout_sheet_lines', function (Blueprint $table): void {
            if (! Schema::hasIndex('advance_payout_sheet_lines', 'advance_payout_lines_adv_idx')) {
                $table->index('advance_id', 'advance_payout_lines_adv_idx');
            }
        });

        Schema::table('advance_payout_sheet_lines', function (Blueprint $table): void {
            if (Schema::hasIndex('advance_payout_sheet_lines', 'advance_payout_sheet_lines_advance_id_unique')) {
                $table->dropUnique('advance_payout_sheet_lines_advance_id_unique');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('advance_payout_sheet_lines')) {
            return;
        }

        Schema::table('advance_payout_sheet_lines', function (Blueprint $table): void {
            if (! Schema::hasIndex('advance_payout_sheet_lines', 'advance_payout_sheet_lines_advance_id_unique')) {
                $table->unique('advance_id', 'advance_payout_sheet_lines_advance_id_unique');
            }
        });
    }
};
