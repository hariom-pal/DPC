<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many officers write a CR in this cadre's channel (2026-11-30): 1 = the Reporting
 * officer; 2 = Reporting and Reviewing; 3 = Reporting, Reviewing and Accepting. The
 * Department Admin answers it on the Pre-DPC, and the CR record asks for only those.
 * Null on a Pre-DPC made before: all three, as until now.
 *
 * Additive: one nullable column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_dpc_proposals', function (Blueprint $table): void {
            $table->unsignedTinyInteger('cr_channel_count')->nullable()->after('government_order_number');
        });
    }

    public function down(): void
    {
        Schema::table('pre_dpc_proposals', function (Blueprint $table): void {
            $table->dropColumn('cr_channel_count');
        });
    }
};
