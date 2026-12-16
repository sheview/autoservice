<?php

namespace App\Modules\Platform\CrossTenant;

use App\Modules\Platform\Models\TenantShare;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\CompanyCodes;
use Illuminate\Support\Collection;

/**
 * The companies that issue and lend parts and assets to one another (config tenancy.checkout_group,
 * by company code). Inside the group the staff of each company may see and ask for the others'
 * parts and assets without a share being set up; outside it nobody may (ShareGateway).
 * Asking makes the request in the owner company: its approver decides, its store hands out and
 * takes back into its own stock (SharedRequests).
 */
class CheckoutGroup
{
    /** What the group gives one another: and only the group. */
    public const ABILITIES = ['parts.view', 'assets.view', 'parts.request', 'assets.request'];

    public static function covers(string $ability): bool
    {
        return in_array($ability, self::ABILITIES, true);
    }

    /**
     * The active companies of the group, by name.
     *
     * @return Collection<int, Tenant>
     */
    public static function members(): Collection
    {
        return collect(config('tenancy.checkout_group', []))
            ->map(fn (string $code) => CompanyCodes::tenant($code))
            ->filter(fn (?Tenant $tenant) => $tenant !== null && ! $tenant->is_platform && $tenant->isActive())
            ->unique('id')
            ->sortBy('name')
            ->values();
    }

    /**
     * The others of the group, for a company of it (none for a company outside it), as shares in
     * force from $fromId: every branch, the abilities of the group. Not stored.
     *
     * @return Collection<int, TenantShare>
     */
    public static function sharesFrom(int $fromId): Collection
    {
        $members = self::members();
        if (! $members->contains('id', $fromId)) {
            return collect();
        }

        return $members
            ->reject(fn (Tenant $tenant) => $tenant->id === $fromId)
            ->map(fn (Tenant $tenant) => (new TenantShare([
                'from_tenant_id' => $fromId,
                'to_tenant_id' => $tenant->id,
                'abilities' => self::ABILITIES,
                'status' => TenantShare::STATUS_ACTIVE,
            ]))->setRelation('toTenant', $tenant))
            ->values();
    }
}
