<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many CRs a DPC takes, and the qualifying total of their marks, are the
 * Department Admin's to state for each DPC (business decisions, 2026-12-08); the
 * CGPSC Admin's promotion rule keeps one line of requirements for every CR year,
 * however many there are.
 *
 *  - `pre_dpc_promotion_sources.cr_years` / `.qualifying_total`: for the DPC raised
 *    from this feeder, stated on the Pre-DPC next to the minimum experience.
 *  - `dpc_proposals.cr_years` / `.qualifying_total`: fixed on the DPC when it is
 *    raised, as the rule is.
 *  - `promotion_cr_rules`: the one line — minimum marks, and whether the CR, the
 *    Integrity Certificate and the Property Return are mandatory — for each CR year.
 *    `cr_years`, `loyalty_years`, `property_years` and `qualifying_average` become
 *    nullable: a rule recorded from now on states no count and no qualifying
 *    total, the DPC does.
 *
 * Additive: every rule recorded before keeps its count and its year-wise lines,
 * and every DPC raised before keeps following them. No row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_dpc_promotion_sources', function (Blueprint $table): void {
            $table->unsignedTinyInteger('cr_years')->nullable()->after('min_experience_years');
            $table->unsignedSmallInteger('qualifying_total')->nullable()->after('cr_years');
        });

        Schema::table('dpc_proposals', function (Blueprint $table): void {
            $table->unsignedTinyInteger('cr_years')->nullable()->after('promotion_cr_rule_id');
            $table->unsignedSmallInteger('qualifying_total')->nullable()->after('cr_years');
        });

        Schema::table('promotion_cr_rules', function (Blueprint $table): void {
            $table->unsignedTinyInteger('cr_years')->nullable()->change();
            $table->unsignedTinyInteger('loyalty_years')->nullable()->change();
            $table->unsignedTinyInteger('property_years')->nullable()->change();
            $table->decimal('qualifying_average', 6, 2)->nullable()->change();

            $table->unsignedSmallInteger('cr_min_marks')->nullable()->after('property_years');
            $table->boolean('cr_mandatory')->nullable()->after('cr_min_marks');
            $table->boolean('loyalty_mandatory')->nullable()->after('cr_mandatory');
            $table->boolean('property_mandatory')->nullable()->after('loyalty_mandatory');
        });
    }

    public function down(): void
    {
        Schema::table('promotion_cr_rules', function (Blueprint $table): void {
            $table->dropColumn(['cr_min_marks', 'cr_mandatory', 'loyalty_mandatory', 'property_mandatory']);
        });

        Schema::table('dpc_proposals', function (Blueprint $table): void {
            $table->dropColumn(['cr_years', 'qualifying_total']);
        });

        Schema::table('pre_dpc_promotion_sources', function (Blueprint $table): void {
            $table->dropColumn(['cr_years', 'qualifying_total']);
        });
    }
};
