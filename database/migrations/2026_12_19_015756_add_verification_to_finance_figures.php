<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// How each verified figure was checked (decisions.md D55). Only a recorded reviewer makes a figure "person";
// a note never does, so the 26-10-28 bulk sign-offs become "automatic".
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('finance_figures', function (Blueprint $table): void {
            $table->enum('verification', ['person', 'corroborated', 'automatic'])->nullable();
        });

        DB::table('finance_figures')->whereIn('status', ['verified', 'superseded'])->update(['verification' => DB::raw(
            "case when reviewed_by is not null then 'person' when note like 'Corroborated%' then 'corroborated' else 'automatic' end"
        )]);

        DB::statement("alter table finance_figures add constraint finance_figures_verification_status_check check (
            (status = 'verified' and verification is not null)
            or (status = 'pending' and verification is null)
            or status in ('superseded', 'rejected')
        )");
    }

    public function down(): void
    {
        DB::statement('alter table finance_figures drop constraint finance_figures_verification_status_check');
        Schema::table('finance_figures', function (Blueprint $table): void {
            $table->dropColumn('verification');
        });
    }
};
