<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\PurchaseRequest;

/**
 * Bought goods in stock that nobody asked to take out yet, waiting for a person: those bought for
 * their tickets and those they asked for (for "my work", Service module).
 */
class PurchasesToCollect
{
    public function __construct(private CollectablePurchases $collectable) {}

    /**
     * @param  list<int>  $ticketIds
     * @return list<array<string, mixed>> as CollectablePurchases, latest first
     */
    public function handle(int $userId, array $ticketIds): array
    {
        $ids = PurchaseRequest::query()
            ->whereIn('status', PurchaseRequest::RECEIVING_STATUSES)
            ->whereColumn('qty_issued', '<', 'qty_registered')
            ->where(fn ($q) => $q->where('requested_by', $userId)->orWhereIn('ticket_id', $ticketIds))
            ->latest('id')->limit(CollectablePurchases::LIMIT)->pluck('id')->map(fn ($id) => (int) $id)->all();

        return $ids === [] ? [] : array_values($this->collectable->handle(null, null, $ids));
    }
}
