<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MoM of 27 November 2026:
 *  - point 1: the seniority lists uploaded on the Pre-DPC — one of the post promoted
 *    to, and one of each post promoted from — shown to the candidates. A row per
 *    list, keyed by its post: the feeder posts are re-saved with every save of the
 *    form, so a list kept on the feeder's own row would be lost with it.
 *  - point 3: the title of the Updated Recruitment Rules (Adyatan Bharti Niyam) PDF.
 *
 * Additive: a nullable column and a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_dpc_proposals', function (Blueprint $table): void {
            $table->string('rules_document_title')->nullable()->after('rules_document_sha256');
        });

        Schema::create('pre_dpc_seniority_lists', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pre_dpc_proposal_id')->constrained('pre_dpc_proposals')->cascadeOnDelete();
            // `to`: the post promoted to; `from`: one post promoted from.
            $table->string('kind', 10);
            $table->foreignId('department_post_id')->constrained('department_posts');
            $table->string('disk', 40);
            $table->string('path');
            $table->string('original_name');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['pre_dpc_proposal_id', 'kind', 'department_post_id'], 'pre_dpc_seniority_lists_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pre_dpc_seniority_lists');
        Schema::table('pre_dpc_proposals', function (Blueprint $table): void {
            $table->dropColumn('rules_document_title');
        });
    }
};
