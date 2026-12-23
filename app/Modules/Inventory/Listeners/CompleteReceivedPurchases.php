<?php

namespace App\Modules\Inventory\Listeners;

use App\Modules\Asset\Events\CheckoutRequestClosed;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\CompletePurchases;

/**
 * An issue/loan request was closed (Asset module): the purchases it handed out were received.
 */
class CompleteReceivedPurchases
{
    public function __construct(private CompletePurchases $complete) {}

    public function handle(CheckoutRequestClosed $event): void
    {
        if ($event->purchaseRequestIds !== []) {
            $this->complete->handle($event->purchaseRequestIds, User::find($event->actorId), $event->requestNo);
        }
    }
}
