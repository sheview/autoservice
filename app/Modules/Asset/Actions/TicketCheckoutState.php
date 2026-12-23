<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Inventory\Actions\TicketsAwaitingPurchases;
use App\Modules\Platform\CrossTenant\SharedRequests;
use App\Modules\Platform\Support\ItemPurpose;
use App\Modules\Platform\Support\Modules;
use Illuminate\Support\Collection;

/**
 * Where the issue/loan requests of some tickets stand (for the Service module), per ticket that has any:
 *   ready     every request for it (sent, not a draft) is finished, and at least one was closed: what
 *             it needed has come, bought or not — the ticket can be closed
 *   delivery  everything handed out for it went to deliver work or as a project spare (no repair):
 *             nothing left to do once it has arrived
 *   requests  the numbers of its closed requests, receivers the names of who received the things
 * A request counts for a ticket when the request or one of its lines is for it (a line's own ticket first).
 */
class TicketCheckoutState
{
    public const DELIVERY_PURPOSES = [ItemPurpose::DELIVERY, ItemPurpose::PROJECT_SPARE];

    /** A request in these is done with; nothing more will come of it. */
    public const FINISHED = [CheckoutRequest::STATUS_CLOSED, CheckoutRequest::STATUS_REJECTED, CheckoutRequest::STATUS_CANCELLED];

    /**
     * @param  list<int>  $ticketIds
     * @return array<int, array{ready: bool, delivery: bool, requests: list<string>, receivers: list<string>}>
     */
    public function handle(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        $requests = CheckoutRequest::query()
            ->with('items.fulfillments')
            ->where('status', '!=', CheckoutRequest::STATUS_DRAFT)
            ->where(fn ($q) => $q->whereIn('ticket_id', $ticketIds)->orWhereHas('items', fn ($q) => $q->whereIn('ticket_id', $ticketIds)))
            ->get();

        // Asked of another company of the group and not finished there: not ready either.
        $waiting = app(SharedRequests::class)->unfinishedTickets($ticketIds);
        // Nor while something is still to be bought or taken out of what was bought.
        if (app(Modules::class)->enabled('inventory')) {
            $waiting = [...$waiting, ...app(TicketsAwaitingPurchases::class)->handle($ticketIds)];
        }

        $state = [];
        foreach ($ticketIds as $ticketId) {
            // Its lines, and the requests they are on.
            $lines = $requests->flatMap(fn (CheckoutRequest $request) => $request->items
                ->filter(fn (CheckoutItem $item) => (int) ($item->ticket_id ?? $request->ticket_id) === $ticketId));
            if ($lines->isEmpty()) {
                continue;
            }
            /** @var Collection<int, CheckoutRequest> $mine */
            $mine = $requests->whereIn('id', $lines->pluck('request_id')->unique());
            $closed = $mine->where('status', CheckoutRequest::STATUS_CLOSED);
            $given = $lines->filter(fn (CheckoutItem $item) => $item->qty_fulfilled > 0);

            $state[$ticketId] = [
                'ready' => $closed->isNotEmpty() && ! in_array($ticketId, $waiting, true) && $mine->every(fn (CheckoutRequest $request) => in_array($request->status, self::FINISHED, true)),
                'delivery' => $given->isNotEmpty() && $given->every(fn (CheckoutItem $item) => in_array($item->purpose, self::DELIVERY_PURPOSES, true)),
                'requests' => $closed->pluck('request_no')->sort()->values()->all(),
                'receivers' => $given->flatMap(fn (CheckoutItem $item) => $item->fulfillments->pluck('received_by_name'))
                    ->filter()->unique()->values()->all(),
            ];
        }

        return $state;
    }

    /**
     * Of these tickets, those whose requests are all finished (ready).
     *
     * @param  list<int>  $ticketIds
     * @return list<int>
     */
    public function ready(array $ticketIds): array
    {
        return array_keys(array_filter($this->handle($ticketIds), fn (array $state) => $state['ready']));
    }
}
