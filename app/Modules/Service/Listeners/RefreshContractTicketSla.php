<?php

namespace App\Modules\Service\Listeners;

use App\Modules\Contract\Events\ContractTermsChanged;
use App\Modules\Service\Actions\RefreshTicketSla;
use App\Modules\Service\Models\Ticket;

/** The contract's SLA changed: its open tickets follow it. */
class RefreshContractTicketSla
{
    public function __construct(private RefreshTicketSla $refresh) {}

    public function handle(ContractTermsChanged $event): void
    {
        $this->refresh->handle(Ticket::query()->where('contract_id', $event->contractId)
            ->whereIn('status', Ticket::OPEN_STATUSES)->get());
    }
}
