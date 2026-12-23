<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\PurchaseRequest;

/**
 * Of these tickets, those something was asked to be bought for that has not all been handed out:
 * the job is not "ready to close" yet.
 */
class TicketsAwaitingPurchases
{
    /** Nothing will come of these. */
    public const DROPPED = [PurchaseRequest::STATUS_REJECTED, PurchaseRequest::STATUS_CANCELLED];

    /**
     * @param  list<int>  $ticketIds
     * @return list<int>
     */
    public function handle(array $ticketIds): array
    {
        return $ticketIds === [] ? [] : PurchaseRequest::query()
            ->whereIn('ticket_id', $ticketIds)
            ->whereNotIn('status', self::DROPPED)
            ->whereColumn('qty_issued', '<', 'quantity')
            ->distinct()->pluck('ticket_id')->map(fn ($id) => (int) $id)->all();
    }
}
