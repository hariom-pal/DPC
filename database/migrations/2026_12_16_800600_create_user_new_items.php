<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The AO's NEW badge (business decision, 2026-12-16): a Pre-DPC received, or a DPC
 * returned to the AO, stays NEW for that AO until the AO opens its detail page —
 * not when the notification list is opened. One row per user, proposal, event and
 * send (`revision_key`), so a later send is NEW again and one AO's opening never
 * clears another's. Additive; separate from `user_notifications.read_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_new_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject_type');
            $table->unsignedBigInteger('subject_id');
            $table->string('event', 40);
            $table->string('revision_key', 64);
            $table->string('label');
            $table->string('url', 512);
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'subject_type', 'subject_id', 'event', 'revision_key'], 'user_new_items_unique');
            $table->index(['user_id', 'seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_new_items');
    }
};
