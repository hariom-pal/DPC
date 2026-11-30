<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DPC Chairman's remark on each candidate the calculation placed in CIR (MoM of
 * 27 November 2026, point 10): written after the calculation, required before the
 * proceeding goes on, and shown beside the department's own reason. One per result of
 * one calculation run: a fresh calculation asks again.
 *
 * Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dpc_cir_remarks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dpc_proposal_id')->constrained('dpc_proposals')->cascadeOnDelete();
            $table->foreignId('dpc_calculation_run_id')->constrained('dpc_calculation_runs')->cascadeOnDelete();
            $table->foreignId('dpc_calculation_result_id')->unique()->constrained('dpc_calculation_results')->cascadeOnDelete();
            $table->longText('remarks');
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dpc_cir_remarks');
    }
};
