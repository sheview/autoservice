<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\PurchaseRequest;

/**
 * The purchase requests made for a ticket, newest first, for its page (Service module): where each
 * stands, and the way to it for whoever may open it.
 */
class PurchasesOfTicket
{
    public const LIMIT = 50;

    /**
     * @return list<array{pr_no: string, item_name: string, quantity: int, unit: string|null, status: string, needed_by: string|null, to_come: int, url: string|null}>
     *                                                                                                                                                                 to_come: how many are not in stock yet (0 when it was turned down)
     */
    public function handle(int $ticketId, User $user): array
    {
        return PurchaseRequest::query()->where('ticket_id', $ticketId)->latest('id')->limit(self::LIMIT)->get()
            ->map(fn (PurchaseRequest $request) => [
                ...$request->only(['pr_no', 'item_name', 'quantity', 'unit', 'status']),
                'needed_by' => $request->needed_by?->toDateString(),
                'to_come' => in_array($request->status, TicketsAwaitingPurchases::DROPPED, true) ? 0 : max(0, $request->quantity - $request->qty_registered),
                'url' => $user->can('view', $request) ? route('inventory.purchase-requests.show', $request) : null,
            ])->all();
    }
}
