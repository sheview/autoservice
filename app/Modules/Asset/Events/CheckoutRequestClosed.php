<?php

namespace App\Modules\Asset\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An issue/loan request was closed (everything handed out and received, loans back): the tickets
 * it was for (its own and its lines') may be done with too (Service module, ResolveDeliveredTickets).
 */
class CheckoutRequestClosed
{
    use Dispatchable;

    /** @param  list<int>  $ticketIds */
    public function __construct(public int $requestId, public array $ticketIds, public int $actorId) {}
}
