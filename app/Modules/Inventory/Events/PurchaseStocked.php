<?php

namespace App\Modules\Inventory\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Something a purchase request brought is in stock (RegisterPurchaseReceipt) and can be taken out:
 * for telling whoever asked for it and the technician of its ticket. Plain values, as the listeners
 * are other modules'. ticketId and requesterId are null when another company of the group asked.
 */
class PurchaseStocked
{
    use Dispatchable;

    public function __construct(
        public int $purchaseRequestId,
        public string $prNo,
        public string $itemName,
        public int $quantity,
        public ?string $unit,
        public ?int $ticketId,
        public ?int $requesterId,
        public int $actorId,
        public string $url,
    ) {}
}
