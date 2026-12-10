<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hourly overtime on a working day (owner decision 2026-10-16), next to the day claims:
 *  - eligible_minutes: what the punches allowed when the claim was made (beyond the shift end, rounded down, capped);
 *  - approved_minutes: what the approver accepted (the claimed minutes, or fewer with a recorded reason).
 * Additive only. Existing rows are untouched: a legacy minute-based row (claim_type legacy_hours) is read as an hourly
 * claim of its requested_minutes, and reports use COALESCE(approved_minutes, requested_minutes).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('overtime_requests') && ! Schema::hasColumn('overtime_requests', 'eligible_minutes')) {
            Schema::table('overtime_requests', function (Blueprint $table) {
                $table->unsignedSmallInteger('eligible_minutes')->nullable();
                $table->unsignedSmallInteger('approved_minutes')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('overtime_requests') && Schema::hasColumn('overtime_requests', 'eligible_minutes')) {
            Schema::table('overtime_requests', fn (Blueprint $t) => $t->dropColumn(['eligible_minutes', 'approved_minutes']));
        }
    }
};
