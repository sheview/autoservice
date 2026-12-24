<?php

namespace App\Modules\Service\Actions;

use App\Modules\Asset\Actions\OwnOpenCheckouts;
use App\Modules\Change\Actions\PendingChangeApprovals;
use App\Modules\Identity\Actions\PendingAccountRequests;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use Carbon\CarbonImmutable;

/**
 * How much of a person's own work is still open, for the numbers after the sidebar items (by route name):
 *
 *   service.my-work          the "to do" list of "my work" as it opens (this month), without own appointments
 *   service.tickets.index    tickets given to them (or to one of their roles, not taken yet) still open
 *   asset.requests.index     issue/loan requests to approve, to hand out or to give back, and their own not finished yet
 *   inventory.purchase-requests.index  purchase requests waiting on them (to approve, order, receive, register)
 *   change.changes.index     changes waiting for them to approve or to check
 *   identity.account-requests.index  people asking for an account, for who may add users
 *
 * Staff only; a customer account gets none. A count of 0 is left out.
 */
class MyOpenWorkCounts
{
    public function __construct(private MyWork $myWork, private Modules $modules, private PendingAccountRequests $pendingAccounts) {}

    /** @return array<string, int> route name => open items */
    public function handle(User $user): array
    {
        if ($user->customer_id !== null || $user->tenant_id === null) {
            return [];
        }

        // The same days "my work" opens on, so its number matches the page.
        $month = CarbonImmutable::now(config('app.timezone'))->startOfMonth();
        $todo = collect($this->myWork->handle(
            $user,
            $month->startOfWeek(CarbonImmutable::SUNDAY),
            $month->endOfMonth()->endOfWeek(CarbonImmutable::SATURDAY)->startOfDay(),
        )['todo'])->reject(fn (array $item) => $item['kind'] === 'personal');

        $checkouts = $this->modules->enabled('asset')
            ? $todo->whereIn('kind', ['approve', 'hand_out', 'loan', 'shared'])->pluck('href')
                ->merge(app(OwnOpenCheckouts::class)->handle($user))
                ->unique()
                ->count()
            : 0;

        return array_filter([
            'service.my-work' => $todo->count(),
            'service.tickets.index' => $todo->where('kind', 'ticket')->count(),
            'asset.requests.index' => $checkouts,
            'inventory.purchase-requests.index' => $todo->where('kind', 'purchase')->count(),
            'change.changes.index' => app(PendingChangeApprovals::class)->handle($user),
            'identity.account-requests.index' => $this->pendingAccounts->handle($user),
        ]);
    }
}
