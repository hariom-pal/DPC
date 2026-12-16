<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How each officer on the Working Officers list was recruited: `direct` or
 * `promotion` (2026-12-16). Nullable: every list uploaded before it has none, and an
 * empty chair has none. It does not change how the vacancy is calculated.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dpc_working_officers', function (Blueprint $table): void {
            $table->string('recruitment_type', 20)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('dpc_working_officers', function (Blueprint $table): void {
            $table->dropColumn('recruitment_type');
        });
    }
};
