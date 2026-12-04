<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a job is done without an MA contract (Ticket::OUTSIDE_CONTRACT): charged per job, the maker's
 * warranty, free of charge, or something else. A real column so reports can count the billable ones.
 * contract_ref stays as the reference typed with it (quotation, PO, paper contract). Only adds a
 * nullable column; tickets already stored keep what they have.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('outside_contract', 20)->nullable()->after('contract_ref');
            $table->index(['tenant_id', 'outside_contract']);
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'outside_contract']);
            $table->dropColumn('outside_contract');
        });
    }
};
