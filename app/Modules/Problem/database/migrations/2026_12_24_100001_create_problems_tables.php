<?php

use App\Modules\Tenancy\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Problem management: the cause behind tickets that keep coming back (or one severe one).
 *
 * - problems: the analysis (5 whys or fishbone), the root cause, the workaround and the permanent fix
 * - problem_tickets: the tickets (incidents) it is behind
 * - problem_events: its timeline
 * - problem_sequences: running numbers (PB-2569-00001)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('problems', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->ulid('ulid')->unique();
            $table->string('problem_no', 50);
            $table->string('title');
            $table->text('description');
            $table->string('priority', 20)->default('medium');
            $table->string('status', 20)->default('open');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_name')->nullable();
            $table->string('analysis_method', 20)->nullable(); // five_whys | fishbone
            $table->json('five_whys')->default('[]');  // [answer to why 1, why 2, ...]
            $table->json('fishbone')->default('{}');   // {people: "...", process: "...", ...}
            $table->text('root_cause')->nullable();
            $table->text('workaround')->nullable();
            $table->text('resolution')->nullable();
            $table->dateTime('known_error_at')->nullable();
            $table->date('monitor_until')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'problem_no']);
            $table->index(['tenant_id', 'status']);
        });
        Rls::enable('problems');

        Schema::create('problem_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('problem_id')->constrained()->restrictOnDelete();
            $table->foreignId('ticket_id')->constrained()->restrictOnDelete();
            $table->timestamps();

            $table->unique(['problem_id', 'ticket_id']);
        });
        Rls::enable('problem_tickets');

        Schema::create('problem_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->foreignId('problem_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->string('type', 30);
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20)->nullable();
            $table->text('body')->nullable();
            $table->timestamps();
        });
        Rls::enable('problem_events');

        Schema::create('problem_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('prefix', 20);
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'prefix']);
        });
        Rls::enable('problem_sequences');
    }

    public function down(): void
    {
        foreach (['problem_sequences', 'problem_events', 'problem_tickets', 'problems'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
