<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;

/**
 * What was asked for on issue/loan requests for a ticket and has not all been handed out: waiting
 * for approval, for the store or for stock (for the Service module).
 */
class CheckoutLinesToHandOut
{
    /** @return list<array{request_no: string, item_name: string, qty: int, unit: string|null}> */
    public function handle(int $ticketId): array
    {
        return CheckoutRequest::query()
            ->with('items')
            ->whereIn('status', [CheckoutRequest::STATUS_PENDING, CheckoutRequest::STATUS_APPROVED, CheckoutRequest::STATUS_PARTIAL])
            ->where(fn ($q) => $q->where('ticket_id', $ticketId)->orWhereHas('items', fn ($q) => $q->where('ticket_id', $ticketId)))
            ->orderBy('id')
            ->get()
            ->flatMap(fn (CheckoutRequest $request) => $request->items
                ->filter(fn (CheckoutItem $item) => (int) ($item->ticket_id ?? $request->ticket_id) === $ticketId
                    && ! in_array($item->status, CheckoutItem::FINISHED, true) && $item->remaining() > 0)
                ->map(fn (CheckoutItem $item) => [
                    'request_no' => $request->request_no,
                    'item_name' => $item->item_name,
                    'qty' => $item->remaining(),
                    'unit' => $item->unit,
                ]))
            ->values()->all();
    }
}
