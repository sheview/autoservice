<?php

namespace App\Modules\Contract\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The service window or the SLA of a contract changed: its open tickets work out their SLA again
 * (Service module, RefreshContractTicketSla).
 */
class ContractTermsChanged
{
    use Dispatchable;

    public function __construct(public int $contractId) {}
}
