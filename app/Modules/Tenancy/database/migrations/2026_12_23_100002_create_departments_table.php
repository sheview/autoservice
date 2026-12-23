<?php

use App\Modules\Tenancy\Support\LiveUnique;
use App\Modules\Tenancy\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A company's departments, the one each user is in, and the one a ticket or PM work order was given to.
 * Only adds a table and nullable columns; nothing stored changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        LiveUnique::add('departments', ['tenant_id', 'name'], 'departments_live_name_unique');
        Rls::enable('departments');

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('department_id')->nullable()->after('branch_id')->constrained()->restrictOnDelete();
        });
        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('assignee_department_id')->nullable()->after('assignee_role')->constrained('departments')->restrictOnDelete();
        });
        Schema::table('pm_visits', function (Blueprint $table) {
            $table->foreignId('assignee_department_id')->nullable()->after('assignee_id')->constrained('departments')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pm_visits', fn (Blueprint $table) => $table->dropConstrainedForeignId('assignee_department_id'));
        Schema::table('tickets', fn (Blueprint $table) => $table->dropConstrainedForeignId('assignee_department_id'));
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('department_id'));
        Schema::dropIfExists('departments');
    }
};
