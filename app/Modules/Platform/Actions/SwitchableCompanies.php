<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use App\Modules\Platform\Support\Impersonation;
use App\Modules\Tenancy\Models\Tenant;

/**
 * The companies listed under "เปลี่ยนบริษัท" in the user menu, the current one marked.
 *
 * Company staff: the companies they have an account in (moved to by SwitchCompany).
 * Platform users who may view as a company: the companies in use (entered by StartImpersonation);
 * past LIMIT the rest are found on the page "บริษัทลูกค้า", which the menu links to.
 */
class SwitchableCompanies
{
    public const LIMIT = 50;

    public function __construct(
        private LinkedAccounts $linkedAccounts,
        private Impersonation $impersonation,
    ) {}

    /**
     * @return list<array{ulid: string, name: string, current: bool}>
     */
    public function handle(User $user, ?Tenant $current): array
    {
        if (! $this->impersonation->active() && ! $current?->is_platform) {
            return $this->linkedAccounts->companiesOf($user);
        }

        if (! $this->impersonation->active() && ! $this->impersonation->mayImpersonate($user)) {
            return [];
        }

        return Tenant::query()
            ->where('is_platform', false)
            ->where(fn ($q) => $q->whereNull('subscription_ends_on')->orWhere('subscription_ends_on', '>=', today()->toDateString()))
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get(['id', 'ulid', 'name'])
            ->map(fn (Tenant $tenant) => ['ulid' => $tenant->ulid, 'name' => $tenant->name, 'current' => $tenant->id === $current?->id])
            ->all();
    }
}
