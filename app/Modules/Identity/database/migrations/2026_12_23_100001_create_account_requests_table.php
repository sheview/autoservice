<?php

use App\Modules\Tenancy\Support\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * People who asked for an account of a company through its sign-up page, with an e-mail they proved
 * is theirs. "pending" until somebody who manages the users approves it (then user_id is the account
 * made) or turns it down.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->index()->constrained()->restrictOnDelete();
            $table->ulid('ulid')->unique();
            $table->string('name');
            $table->string('email');
            $table->string('phone', 50);
            $table->string('position')->nullable();
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('reject_reason', 500)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('reviewed_by_name')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // When they agreed to their details being kept for this (PDPA).
            $table->dateTime('consented_at');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status']);
            // One request waiting per e-mail and company; NULLs (answered or deleted) never collide.
            $table->string('pending_email')->nullable()->storedAs("IF(status = 'pending' AND deleted_at IS NULL, email, NULL)");
            $table->unique(['tenant_id', 'pending_email'], 'account_requests_pending_unique');
        });
        DB::statement("ALTER TABLE account_requests ADD CONSTRAINT account_requests_status_check CHECK (status IN ('pending', 'approved', 'rejected'))");
        Rls::enable('account_requests');
    }

    public function down(): void
    {
        Schema::dropIfExists('account_requests');
    }
};
