<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Administrative Acceptance (2026-11-30): the document the AH uploads before
 * approving a DPC to the Secretary — afresh every time it is sent. Kept, never
 * replaced: each upload is a row, and the approval it went with is signed with its
 * digest.
 *
 * Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dpc_administrative_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('dpc_proposal_id')->constrained('dpc_proposals')->cascadeOnDelete();
            $table->string('disk', 20);
            $table->string('path');
            $table->string('original_name');
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->constrained('users');
            $table->timestamp('uploaded_at');
            // The approval it went with, once the AH signs.
            $table->foreignId('signature_id')->nullable()->constrained('signatures')->nullOnDelete();
            $table->timestamps();
            $table->index(['dpc_proposal_id', 'uploaded_at'], 'dpc_admin_acceptances_proposal_uploaded');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dpc_administrative_acceptances');
    }
};
