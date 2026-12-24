<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\CheckoutGroup;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use App\Modules\Platform\Support\Impersonation;
use App\Modules\Platform\Support\Modules;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;

/**
 * The companies to choose from before opening a ticket, and whether the person may open one there.
 * Only the companies of our group (config tenancy.checkout_group), whose jobs get mixed up: staff get
 * those they have an account in, a platform user viewing as one of them gets them all. Empty = not
 * asked: working in a company outside the group, or in only one of it.
 */
class TicketCompanies
{
    public function __construct(
        private LinkedAccounts $linkedAccounts,
        private TenantContext $context,
        private Modules $modules,
        private Impersonation $impersonation,
    ) {}

    /**
     * @return list<array{ulid: string, name: string, current: bool, can_open: bool}>
     */
    public function handle(User $user): array
    {
        $here = $this->context->id();
        $group = CheckoutGroup::members();
        if (! $group->contains('id', $here)) {
            return [];
        }

        $viewing = $this->impersonation->actingAs($user);
        if (! $viewing) {
            $own = array_column($this->linkedAccounts->companiesOf($user), 'ulid');
            $group = $group->whereIn('ulid', $own);
        }
        if ($group->count() < 2) {
            return [];
        }

        return $group->map(function (Tenant $tenant) use ($user, $here, $viewing) {
            $account = $viewing ? $user : $this->linkedAccounts->accountIn($user, $tenant->id);

            return [
                'ulid' => $tenant->ulid,
                'name' => $tenant->name,
                'current' => $tenant->id === $here,
                'can_open' => $account !== null && $this->canOpen($account, $tenant),
            ];
        })->values()->all();
    }

    /** Whether this account of $tenant (or a platform user viewing as a company) may open tickets there. */
    public function canOpen(User $account, Tenant $tenant): bool
    {
        if ($this->impersonation->actingAs($account)) {
            return $this->modules->enabled('service', $tenant) && $this->impersonation->allows('tickets.create');
        }

        return $this->context->run($tenant, fn () => $this->modules->enabled('service', $tenant) && $account->can('tickets.create'));
    }
}
