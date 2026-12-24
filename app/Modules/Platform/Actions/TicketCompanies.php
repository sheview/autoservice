<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use App\Modules\Platform\Support\Modules;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;

/**
 * The companies a person who works in several must choose from before opening a ticket, and whether
 * they may open one there. Empty for everyone with one company: they are not asked.
 */
class TicketCompanies
{
    public function __construct(
        private LinkedAccounts $linkedAccounts,
        private TenantContext $context,
        private Modules $modules,
    ) {}

    /**
     * @return list<array{ulid: string, name: string, current: bool, can_open: bool}>
     */
    public function handle(User $user): array
    {
        $companies = $this->linkedAccounts->companiesOf($user);
        if (count($companies) < 2) {
            return [];
        }

        $tenants = Tenant::whereIn('ulid', array_column($companies, 'ulid'))->get()->keyBy('ulid');

        return array_map(function (array $company) use ($user, $tenants) {
            $tenant = $tenants[$company['ulid']];
            $account = $this->linkedAccounts->accountIn($user, $tenant->id);

            return [...$company, 'can_open' => $account !== null && $this->canOpen($account, $tenant)];
        }, $companies);
    }

    /** Whether this account of $tenant may open tickets there. */
    public function canOpen(User $account, Tenant $tenant): bool
    {
        return $this->context->run($tenant, fn () => $this->modules->enabled('service', $tenant) && $account->can('tickets.create'));
    }
}
