<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AO's request to the Department Admin to correct an approved Pre-DPC
 * (confirmed workflow, 2026-12-16): the Department Admin may open an amendment of
 * it only while a request is open, and the AO may not send the DPC to the AH
 * until the corrected Pre-DPC is accepted again. Closed, never deleted. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pre_dpc_correction_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pre_dpc_proposal_id')->constrained('pre_dpc_proposals')->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users');
            $table->text('reason');
            $table->timestamp('requested_at');
            // The amended version the Department Admin opened for it.
            $table->foreignId('amendment_id')->nullable()->constrained('pre_dpc_proposals')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            // 'accepted' (the amendment was accepted) or 'withdrawn' (by the AO).
            $table->string('outcome', 20)->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');
            $table->timestamps();

            $table->index(['pre_dpc_proposal_id', 'closed_at'], 'pre_dpc_corrections_open');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pre_dpc_correction_requests');
    }
};
