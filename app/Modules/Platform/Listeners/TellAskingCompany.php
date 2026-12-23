<?php

namespace App\Modules\Platform\Listeners;

use App\Modules\Inventory\Events\PurchaseStocked;
use App\Modules\Platform\CrossTenant\SharedPurchases;

/**
 * Bought by the central purchaser for another company of the group: its people are told there.
 */
class TellAskingCompany
{
    public function __construct(private SharedPurchases $purchases) {}

    public function handle(PurchaseStocked $event): void
    {
        $this->purchases->tellArrived($event);
    }
}
