<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The DPC Chairman's "Karyawahi Vivran" on Generate Proceeding (MoM of 27 November
 * 2026, point 12): the calculation it was made on, the instructions ticked (their
 * wording kept as it stood), "None of the Above", and the Chairman's remark.
 *
 * Additive: a new table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dpc_karyavahi_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('dpc_proceeding_id')->constrained('dpc_proceedings')->cascadeOnDelete();
            $table->foreignId('dpc_calculation_run_id')->constrained('dpc_calculation_runs');
            // [{id, text_en, text_hi}] as ticked — the wording kept, should the master change.
            $table->json('instructions');
            $table->boolean('none_of_the_above')->default(false);
            $table->longText('remarks')->nullable();
            $table->foreignId('requested_by')->constrained('users');
            $table->timestamp('requested_at');
            $table->timestamps();
            $table->index(['dpc_proceeding_id', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dpc_karyavahi_requests');
    }
};
