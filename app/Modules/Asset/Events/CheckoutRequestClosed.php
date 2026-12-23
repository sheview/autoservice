<?php

namespace App\Modules\Asset\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An issue/loan request was closed (everything handed out and received, loans back): the tickets
 * it was for (its own and its lines') may be done with too (Service module, ResolveDeliveredTickets).
 * What it handed out of purchases ($purchaseRequestIds: those no other open request still hands out)
 * was received (Inventory module, CompleteReceivedPurchases).
 */
class CheckoutRequestClosed
{
    use Dispatchable;

    /**
     * @param  list<int>  $ticketIds
     * @param  list<int>  $purchaseRequestIds
     */
    public function __construct(
        public int $requestId,
        public array $ticketIds,
        public int $actorId,
        public array $purchaseRequestIds = [],
        public string $requestNo = '',
    ) {}
}
