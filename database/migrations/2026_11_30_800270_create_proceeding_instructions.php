<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The pre-written instructions offered to the DPC Chairman on Generate Proceeding
 * (MoM of 27 November 2026, point 12), kept by the CGPSC Admin in Hindi and English.
 * Their wording is the Commission's to send: the table starts empty, and nothing is
 * seeded.
 *
 * Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proceeding_instructions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('sort_order')->default(1);
            $table->text('text_en');
            $table->text('text_hi');
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proceeding_instructions');
    }
};
