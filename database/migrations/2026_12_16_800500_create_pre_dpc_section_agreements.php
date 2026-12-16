<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AO's Agree on each section of a sent Pre-DPC (business decision, 2026-12-16):
 * Pre-DPC Details and Vacancy Management, each agreed separately before Accept with
 * eSign opens. One row per AO, Pre-DPC, send (`revision_key`) and section, so a
 * resend asks for both again while the earlier Agrees stay on record. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pre_dpc_section_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pre_dpc_proposal_id')->constrained('pre_dpc_proposals')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->unsignedInteger('version');
            $table->string('revision_key', 64);
            $table->string('section', 30);
            $table->timestamp('agreed_at');
            $table->timestamps();

            $table->unique(['pre_dpc_proposal_id', 'user_id', 'revision_key', 'section'], 'pre_dpc_agreements_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pre_dpc_section_agreements');
    }
};
