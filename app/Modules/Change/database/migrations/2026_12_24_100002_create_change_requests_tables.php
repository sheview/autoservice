<?php

use App\Modules\Tenancy\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Change management: changes to systems and equipment that are planned, approved by someone else,
 * carried out and checked. A change may be the permanent fix of a problem (problem_id).
 *
 * - change_requests, change_request_events (timeline), change_request_sequences (CR-2569-00001)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->ulid('ulid')->unique();
            $table->string('change_no', 50);
            $table->foreignId('problem_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('title');
            $table->string('type', 20)->default('normal');   // standard | normal | emergency
            $table->string('risk', 20)->default('medium');   // low | medium | high
            $table->string('status', 20)->default('draft');
            $table->text('reason');
            $table->text('impact');
            $table->text('plan');
            $table->text('rollback_plan');
            $table->dateTime('planned_start_at');
            $table->dateTime('planned_end_at');
            $table->foreignId('implementer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name')->nullable();
            $table->string('approved_by_name')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->string('result', 20)->nullable();        // success | failed | rolled_back
            $table->text('result_note')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'change_no']);
            $table->index(['tenant_id', 'status']);
        });
        Rls::enable('change_requests');

        Schema::create('change_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('change_request_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->string('type', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
        });
        Rls::enable('change_request_events');

        Schema::create('change_request_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('prefix', 20);
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'prefix']);
        });
        Rls::enable('change_request_sequences');
    }

    public function down(): void
    {
        foreach (['change_request_sequences', 'change_request_events', 'change_requests'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
