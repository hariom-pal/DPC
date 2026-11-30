<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Integrity of a CR year is one of three (2026-11-30): Certified, Not certified, Not
 * mentioned — the Administrator's own master. Every one asks the Department's decision
 * (Certified / Not certified), which decides Fit or Unfit; the Department's letter is
 * asked when the decision contradicts the CR (Certified ↔ Not certified), and always
 * for Not mentioned. `certification` says which of the three an option is.
 *
 * The earlier combined options (certified_good, …) are made inactive, never deleted:
 * a CR year already recorded with one keeps it.
 */
return new class extends Migration
{
    private const OPTIONS = [
        ['certified', 'Certified', 'प्रमाणित', true, 10],
        ['not_certified', 'Not certified', 'प्रमाणित नहीं', false, 20],
        ['not_mentioned', 'Not mentioned', 'उल्लेख नहीं', false, 30],
    ];

    private const EARLIER = ['certified_good', 'not_certified_adverse', 'not_certified_good', 'not_mentioned_good', 'not_mentioned_adverse'];

    public function up(): void
    {
        Schema::table('integrity_options', function (Blueprint $table): void {
            $table->string('certification', 20)->nullable()->after('needs_departmental_view');
        });

        foreach (self::OPTIONS as [$code, $en, $hi, $fit, $order]) {
            if (DB::table('integrity_options')->where('code', $code)->exists()) {
                continue;
            }

            DB::table('integrity_options')->insert([
                'uuid' => (string) Str::uuid(),
                'code' => $code,
                'name_en' => $en,
                'name_hi' => $hi,
                // The Department's decision decides; the flag is read only without one.
                'fit' => $fit,
                'needs_departmental_view' => true,
                'certification' => $code,
                'sort_order' => $order,
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('integrity_options')->whereIn('code', self::EARLIER)->update(['status' => 'inactive', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('integrity_options')->whereIn('code', self::EARLIER)->update(['status' => 'active', 'updated_at' => now()]);
        DB::table('integrity_options')->whereIn('code', array_column(self::OPTIONS, 0))->update(['status' => 'inactive', 'updated_at' => now()]);

        Schema::table('integrity_options', function (Blueprint $table): void {
            $table->dropColumn('certification');
        });
    }
};
