<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A ticket may be given to a role (e.g. technician) instead of a person: everyone with that role
 * sees it in "my work" and may take it; whoever starts the work becomes its assignee and the role
 * is cleared. Holds the role's name; null when given to a person or to no one.
 * Only adds a column; nothing stored changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('assignee_role', 100)->nullable()->after('assignee_id');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('assignee_role');
        });
    }
};
