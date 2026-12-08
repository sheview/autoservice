<?php

namespace App\Modules\Service\Actions;

use App\Modules\Contract\Actions\ContractTerms;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketSla;
use Illuminate\Support\Collection;

/**
 * Works out the SLA of open tickets again from their contract as it is now (the default SLA out
 * of contract, or for a priority the contract has none for): after the contract's SLA was changed,
 * or for tickets opened before they had one. Closed jobs keep the SLA they were measured by.
 */
class RefreshTicketSla
{
    public function __construct(private ContractTerms $contractTerms, private TicketSla $sla) {}

    /**
     * @param  Collection<int, Ticket>  $tickets
     * @return int how many changed
     */
    public function handle(Collection $tickets): int
    {
        $open = $tickets->filter(fn (Ticket $ticket) => in_array($ticket->status, Ticket::OPEN_STATUSES, true));
        $terms = $this->contractTerms->handle($open->pluck('contract_id')->filter()->map(fn ($id) => (int) $id)->values()->all());

        $changed = 0;
        foreach ($open as $ticket) {
            $this->sla->applyTerms($ticket, $ticket->contract_id === null ? null : ($terms[$ticket->contract_id] ?? null));
            if ($ticket->isDirty()) {
                $ticket->save();
                $changed++;
            }
        }

        return $changed;
    }
}
