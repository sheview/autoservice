<?php

namespace App\Modules\Service\Listeners;

use App\Modules\Asset\Actions\TicketCheckoutState;
use App\Modules\Asset\Events\CheckoutRequestClosed;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Actions\QuickCloseTicket;
use App\Modules\Service\Actions\ResolveCheckedOutTicket;
use App\Modules\Service\Models\Ticket;
use Illuminate\Validation\ValidationException;

/**
 * A ticket opened only to take things out to deliver work (every line handed out for it is a
 * delivery or a project spare) is done once its requests are: marked done (resolved) on its own,
 * so nobody has to come back to close it. A repair (anything replaced) is still closed by the
 * technician, with what was fixed; it shows as "ready to close" meanwhile.
 */
class ResolveDeliveredTickets
{
    public function __construct(private TicketCheckoutState $checkouts, private ResolveCheckedOutTicket $resolve) {}

    public function handle(CheckoutRequestClosed $event): void
    {
        $actor = User::query()->find($event->actorId);
        if ($actor === null) {
            return;
        }

        foreach ($this->checkouts->handle($event->ticketIds) as $ticketId => $state) {
            $ticket = Ticket::query()->find($ticketId);
            if (! $state['ready'] || ! $state['delivery'] || $ticket === null || ! in_array($ticket->status, QuickCloseTicket::CLOSABLE, true)) {
                continue;
            }
            try {
                $this->resolve->handle($ticket, $actor, $state);
            } catch (ValidationException) {
                // It stays open, "ready to close", for someone to close by hand: never a reason to undo the request's close.
            }
        }
    }
}
