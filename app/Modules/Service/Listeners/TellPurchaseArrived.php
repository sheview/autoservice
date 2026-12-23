<?php

namespace App\Modules\Service\Listeners;

use App\Modules\Inventory\Events\PurchaseStocked;
use App\Modules\Service\Actions\TellGoodsArrived;

/**
 * Bought by our own company: tells whoever asked and the technician of the ticket.
 */
class TellPurchaseArrived
{
    public function __construct(private TellGoodsArrived $tell) {}

    public function handle(PurchaseStocked $event): void
    {
        if ($event->ticketId === null && $event->requesterId === null) {
            return; // asked for by another company (Platform: TellAskingCompany)
        }

        $this->tell->handle([
            'no' => $event->prNo, 'item' => $event->itemName, 'qty' => $event->quantity, 'unit' => $event->unit, 'company' => null,
        ], $event->ticketId, $event->requesterId, $event->actorId, $event->url);
    }
}
