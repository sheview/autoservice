<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The contract of a ticket typed by hand (number or name), for a customer with no contract in the
 * system that covers the job: staff must give a contract on every ticket they open. Such a ticket
 * has no SLA. Only adds a column; nothing stored changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('contract_ref')->nullable()->after('contract_id');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('contract_ref');
        });
    }
};
