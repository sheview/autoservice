<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the contract pays for the parts of its jobs. When it does not (and for jobs outside any
 * contract) the customer approves a part change before the part is asked for. Existing contracts
 * keep working as they did: parts included.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->boolean('parts_included')->default(true)->after('require_signature');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('parts_included');
        });
    }
};
