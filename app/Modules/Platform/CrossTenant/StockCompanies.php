<?php

namespace App\Modules\Platform\CrossTenant;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\Collection;

/**
 * Whose stock a new part or asset goes into: the company being worked in, or another company of
 * the checkout group (CheckoutGroup::STOCK, through the ShareGateway). The record is made inside
 * that company, as its own (its codes, categories, storage locations, branches); whether the user
 * may add parts or assets at all is decided in their own company before moving there.
 */
class StockCompanies
{
    public function __construct(
        private ShareGateway $gateway,
        private TenantContext $context,
        private Modules $modules,
    ) {}

    /**
     * The companies to pick from, by name, the current one marked; none when the user can only
     * add to the company they work in.
     *
     * @param  string  $module  the module of what is added (asset, inventory): on in the other company
     * @return list<array{ulid: string, name: string, current: bool}>
     */
    public function options(User $user, string $module): array
    {
        $others = $this->others($user, $module);
        $current = $this->context->tenant();
        if ($others->isEmpty() || $current === null) {
            return [];
        }

        return $others->push($current)
            ->sortBy('name')
            ->map(fn (Tenant $tenant) => ['ulid' => $tenant->ulid, 'name' => $tenant->name, 'current' => $tenant->id === $current->id])
            ->values()
            ->all();
    }

    /**
     * The company picked by its ulid: null for the company being worked in (or none picked);
     * 403 for a company the user may not add to.
     */
    public function target(User $user, ?string $ulid, string $module): ?Tenant
    {
        $ulid = trim((string) $ulid);
        if ($ulid === '' || $ulid === $this->context->tenant()?->ulid) {
            return null;
        }

        $tenant = $this->others($user, $module)->firstWhere('ulid', $ulid);
        abort_if($tenant === null, 403);

        return $tenant;
    }

    /**
     * Runs the callback inside $target (a company of target()).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function run(User $user, Tenant $target, callable $callback): mixed
    {
        return $this->gateway->run($user, $target, CheckoutGroup::STOCK, fn () => $callback());
    }

    /** @return Collection<int, Tenant> */
    private function others(User $user, string $module): Collection
    {
        return $this->gateway->targets($user, CheckoutGroup::STOCK)
            ->filter(fn (Tenant $tenant) => $this->modules->enabled($module, $tenant))
            ->values();
    }
}
