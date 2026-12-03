<?php

namespace App\Modules\Service\Actions;

use App\Modules\Asset\Actions\TicketCheckoutState;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Marks done many tickets at once (ticked on the ticket list): each whose requests are all
 * finished and that the user may finish (ResolveCheckedOutTicket); the others are left as they are.
 */
class ResolveReadyTickets
{
    public function __construct(private TicketCheckoutState $checkouts, private ResolveCheckedOutTicket $resolve) {}

    /**
     * @param  Collection<int, Ticket>  $tickets
     * @return array{done: list<string>, skipped: list<string>} ticket numbers
     */
    public function handle(Collection $tickets, User $actor): array
    {
        $states = $this->checkouts->handle($tickets->pluck('id')->map(fn ($id) => (int) $id)->all());
        $done = $skipped = [];

        foreach ($tickets as $ticket) {
            $state = $states[$ticket->id] ?? null;
            if ($state === null || ! $actor->can('resolve', $ticket)) {
                $skipped[] = $ticket->ticket_no;

                continue;
            }
            try {
                $this->resolve->handle($ticket, $actor, $state);
                $done[] = $ticket->ticket_no;
            } catch (ValidationException) {
                $skipped[] = $ticket->ticket_no;
            }
        }

        return ['done' => $done, 'skipped' => $skipped];
    }
}
