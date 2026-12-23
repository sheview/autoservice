<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutFulfillment;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;

/**
 * A ticket was closed: what the store handed out for it has arrived, so its receipt is confirmed in
 * the name of whoever closed the job, and a request with nothing else left closes too (which completes
 * the purchases it took out). Not touched: what is not handed out yet, lines for other tickets, and
 * hand-outs reported as short or missing, which someone has to sort out. A loan is still followed
 * until it is back.
 */
class ReceiveTicketCheckouts
{
    public function __construct(private ConfirmCheckoutReceipt $confirm) {}

    public function handle(int $ticketId, User $actor): void
    {
        $requests = CheckoutRequest::query()
            ->with('items.fulfillments')
            ->whereIn('status', [CheckoutRequest::STATUS_PARTIAL, CheckoutRequest::STATUS_FULFILLED])
            ->where(fn ($q) => $q->where('ticket_id', $ticketId)->orWhereHas('items', fn ($q) => $q->where('ticket_id', $ticketId)))
            ->orderBy('id')
            ->get();

        foreach ($requests as $request) {
            $arrived = $request->items
                ->filter(fn (CheckoutItem $item) => (int) ($item->ticket_id ?? $request->ticket_id) === $ticketId)
                ->flatMap->fulfillments
                ->filter(fn (CheckoutFulfillment $handOut) => $handOut->awaitsReceipt())
                ->map(fn (CheckoutFulfillment $handOut) => (int) $handOut->id)->values()->all();

            if ($arrived !== []) {
                $this->confirm->handle($request, $actor, fulfillmentIds: $arrived);
            }
        }
    }
}
