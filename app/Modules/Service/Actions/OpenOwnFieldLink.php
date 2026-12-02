<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Models\TicketFieldLink;
use Illuminate\Validation\ValidationException;

/**
 * One of our own technicians opens the job's on-site form (the one outside technicians get by link)
 * from the ticket page, on a phone, an iPad or a computer turned to the customer: in their own name,
 * nothing to type. Their link of the day is used again while it works, or a new one is made (kept in
 * the ticket's history, internal).
 */
class OpenOwnFieldLink
{
    public function __construct(private RecordTicketEvent $recordEvent) {}

    public function handle(Ticket $ticket, User $actor): TicketFieldLink
    {
        if (in_array($ticket->status, [Ticket::STATUS_CLOSED, Ticket::STATUS_CANCELLED], true)) {
            throw ValidationException::withMessages(['field_form' => __('service.field_links.ticket_closed')]);
        }

        $open = TicketFieldLink::query()
            ->where('ticket_id', $ticket->id)
            ->where('mode', TicketFieldLink::MODE_STAFF)
            ->where('created_by', $actor->id)
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();
        if ($open !== null) {
            return $open;
        }

        $link = TicketFieldLink::create([
            'ticket_id' => $ticket->id,
            'token' => TicketFieldLink::newToken(),
            'mode' => TicketFieldLink::MODE_STAFF,
            'holder_name' => $actor->name,
            'holder_company' => $ticket->tenant?->name,
            'holder_phone' => $actor->phone,
            'expires_at' => now()->addDays(TicketFieldLink::STAFF_DAYS)->endOfDay(),
            'created_by' => $actor->id,
            'created_by_name' => $actor->name,
        ]);

        $this->recordEvent->handle($ticket, TicketEvent::TYPE_UPDATED, $actor, [
            'body' => __('service.field_links.created_staff', ['name' => $link->holder_name, 'until' => $link->expires_at->format('d/m/Y')]),
            'is_internal' => true,
        ]);

        return $link;
    }
}
