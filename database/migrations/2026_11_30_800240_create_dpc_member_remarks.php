<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A committee member's Remark on a candidate (MoM of 27 November 2026, point 8): it
 * replaces Disagree, goes to the DPC Chairman, and never holds the DPC up. Given until
 * 24 hours before the sitting, without an Agree first — so it is its own row, not a
 * flag on the Agree.
 *
 * Every Disagree already recorded is carried over as a Remark; the old columns on
 * dpc_candidate_reviews are left as they were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dpc_member_remarks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dpc_proposal_id')->constrained('dpc_proposals')->cascadeOnDelete();
            $table->foreignId('dpc_evaluation_row_id')->constrained('dpc_evaluation_rows')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            // No length limit, by instruction (2026-11-25).
            $table->longText('remarks');
            $table->timestamps();
            $table->index(['dpc_proposal_id', 'dpc_evaluation_row_id'], 'dpc_member_remarks_proposal_row');
        });

        DB::table('dpc_candidate_reviews')->whereNotNull('disagreed_at')->orderBy('id')->each(function (object $review): void {
            DB::table('dpc_member_remarks')->insert([
                'dpc_proposal_id' => $review->dpc_proposal_id,
                'dpc_evaluation_row_id' => $review->dpc_evaluation_row_id,
                'user_id' => $review->user_id,
                'remarks' => (string) $review->disagree_remarks,
                'created_at' => $review->disagreed_at,
                'updated_at' => $review->disagreed_at,
            ]);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dpc_member_remarks');
    }
};
