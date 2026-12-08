<?php

use App\Modules\Service\Actions\RefreshTicketSla;
use App\Modules\Service\Models\Ticket;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Database\Migrations\Migration;

/**
 * Open tickets with no SLA (out of contract, a priority the contract had none for, or opened
 * before the contract's SLA was entered) get one now: their contract's as it is, else the default
 * (config/sla.php), counted from when they were opened. A due time already passed is not e-mailed
 * as a breach: it was missed before anyone could know of it. Data only, no schema change.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Tenant::query()->get() as $tenant) {
            app(TenantContext::class)->run($tenant, function () {
                $tickets = Ticket::query()->whereIn('status', Ticket::OPEN_STATUSES)
                    ->where(fn ($q) => $q->whereNull('response_minutes')->orWhereNull('resolve_minutes')->orWhereNull('service_window'))
                    ->get();
                if ($tickets->isEmpty()) {
                    return;
                }

                app(RefreshTicketSla::class)->handle($tickets);

                $now = now();
                Ticket::query()->whereKey($tickets->modelKeys())->whereNull('response_breach_notified_at')
                    ->where('response_due_at', '<', $now)->update(['response_breach_notified_at' => $now]);
                Ticket::query()->whereKey($tickets->modelKeys())->whereNull('resolve_breach_notified_at')
                    ->where('resolve_due_at', '<', $now)->update(['resolve_breach_notified_at' => $now]);
            });
        }
    }

    public function down(): void
    {
        // The SLA stays: tickets may have been measured by it since.
    }
};
