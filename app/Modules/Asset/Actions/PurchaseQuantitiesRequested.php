<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;

/**
 * How much of what each purchase brought is already asked for on an issue/loan request and not
 * handed out yet (waiting, approved or backordered; drafts hold nothing), for the Inventory module:
 * it is not offered a second time.
 */
class PurchaseQuantitiesRequested
{
    /**
     * @param  list<int>  $purchaseRequestIds
     * @return array<int, int> purchase request id => quantity
     */
    public function handle(array $purchaseRequestIds): array
    {
        return CheckoutItem::query()
            ->whereIn('purchase_request_id', $purchaseRequestIds)
            ->whereIn('status', [CheckoutItem::STATUS_PENDING, ...CheckoutItem::TO_FULFILL])
            ->whereHas('request', fn ($q) => $q->whereNull('deleted_at')->whereIn('status', CheckoutRequest::OPEN_STATUSES))
            ->get()
            ->groupBy('purchase_request_id')
            ->map(fn ($items) => (int) $items->sum(fn (CheckoutItem $item) => $item->status === CheckoutItem::STATUS_PENDING ? $item->qty_requested : $item->remaining()))
            ->all();
    }
}
