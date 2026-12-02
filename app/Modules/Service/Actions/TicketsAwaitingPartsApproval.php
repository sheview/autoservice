<?php

namespace App\Modules\Service\Actions;

use App\Modules\Contract\Actions\ContractsWithoutParts;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketNumber;

/**
 * Of these tickets, those whose parts the customer pays for — outside any contract of the system,
 * or under one that does not include parts — and on which the customer has not yet signed for a
 * part change (ApprovePartsChange). Parts for them are not asked for until the customer approves.
 * Nothing without the contract module (no contract says what it covers).
 */
class TicketsAwaitingPartsApproval
{
    public function __construct(private Modules $modules) {}

    /**
     * @param  list<int|null>  $ticketIds
     * @return array<int, string> ticket id => ticket number as shown
     */
    public function handle(array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_filter($ticketIds)));
        if ($ticketIds === [] || ! $this->modules->enabled('contract')) {
            return [];
        }

        $tickets = Ticket::query()->whereKey($ticketIds)->get(['id', 'tenant_id', 'ticket_no', 'contract_id']);
        $withoutParts = app(ContractsWithoutParts::class)->handle($tickets->pluck('contract_id')->filter()->all());
        $charged = $tickets->filter(fn (Ticket $t) => $t->contract_id === null || in_array((int) $t->contract_id, $withoutParts, true));
        if ($charged->isEmpty()) {
            return [];
        }

        $approved = Ticket::query()->whereKey($charged->modelKeys())
            ->whereHas('media', fn ($q) => $q->where('collection_name', Ticket::PARTS_APPROVAL))
            ->pluck('id')->all();

        return $charged->reject(fn (Ticket $t) => in_array($t->id, $approved))
            ->mapWithKeys(fn (Ticket $t) => [$t->id => TicketNumber::shown($t->ticket_no, $t->tenant_id)])->all();
    }
}
