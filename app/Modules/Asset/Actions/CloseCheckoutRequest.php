<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Events\CheckoutRequestClosed;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Asset\Support\CheckoutStatus;
use App\Modules\Identity\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Closes a request once every line is finished (handed out in full, rejected or cancelled): never
 * while a line still waits for a decision, is partly handed out or backordered. Lent assets are
 * still followed up line by line until they come back. Tells the tickets it was for and the
 * purchases it handed out (CheckoutRequestClosed).
 */
class CloseCheckoutRequest
{
    public function handle(CheckoutRequest $request, User $actor): CheckoutRequest
    {
        if (! CheckoutStatus::closable($request)) {
            throw ValidationException::withMessages(['request' => __('asset.requests.not_closable')]);
        }

        $request->update(['status' => CheckoutRequest::STATUS_CLOSED, 'closed_at' => now()]);

        activity()->performedOn($request)->causedBy($actor)->event('checkout_request_closed')
            ->withProperties(['request_no' => $request->request_no])
            ->log('ปิดใบเบิก/ยืม '.$request->request_no);

        // The tickets it was for may be done with now (Service module).
        $ticketIds = $request->items()->pluck('ticket_id')->push($request->ticket_id)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $purchaseIds = $this->receivedPurchases($request);
        if ($ticketIds !== [] || $purchaseIds !== []) {
            CheckoutRequestClosed::dispatch($request->id, $ticketIds, $actor->id, $purchaseIds, $request->request_no);
        }

        return $request;
    }

    /** @return list<int> the purchases it handed out, less those another request not closed yet is also handing out */
    private function receivedPurchases(CheckoutRequest $request): array
    {
        $ids = $request->items()->where('qty_fulfilled', '>', 0)->pluck('purchase_request_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($ids->isEmpty()) {
            return [];
        }
        $elsewhere = CheckoutItem::query()->whereIn('purchase_request_id', $ids)->where('qty_fulfilled', '>', 0)
            ->whereHas('request', fn ($q) => $q->whereNull('deleted_at')->where('status', '!=', CheckoutRequest::STATUS_CLOSED))
            ->pluck('purchase_request_id')->map(fn ($id) => (int) $id);

        return $ids->diff($elsewhere)->values()->all();
    }
}
