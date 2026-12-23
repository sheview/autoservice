<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\CollectablePurchases;
use App\Modules\Platform\CrossTenant\SharedPurchases;
use App\Modules\Platform\Support\Modules;

/**
 * Bought goods in stock that can be taken out on a ticket with one press: bought for it, or asked
 * for by the user with no ticket; here (purchase) or at the central purchaser of the group (link).
 */
class GoodsToCollect
{
    public function __construct(private Modules $modules, private CollectablePurchases $own, private SharedPurchases $shared) {}

    /**
     * @return list<array{purchase: int|null, link: int|null, company: string|null, pr_no: string, item_name: string, unit: string, qty: int, for_ticket: bool, customer_name: string|null}>
     */
    public function handle(int $ticketId, User $user): array
    {
        $own = $this->modules->enabled('asset') && $this->modules->enabled('inventory')
            ? collect($this->own->handle($ticketId, $user->id))->map(fn (array $row) => [
                'purchase' => $row['id'], 'link' => null, 'company' => null,
                ...collect($row)->only(['pr_no', 'item_name', 'unit', 'qty', 'for_ticket', 'customer_name'])->all(),
            ])->values()->all()
            : [];

        return [...$own, ...array_map(fn (array $row) => ['purchase' => null, ...$row], $this->shared->collectable($user, $ticketId))];
    }
}
