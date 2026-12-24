<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Models\TicketRemovedPart;

/**
 * What was reported, found and done on tickets, oldest first, for the Problem module to look for the
 * cause behind them. Only tickets the user can see; no customer, contact or serial number.
 */
class TicketFacts
{
    /**
     * @param  list<string>  $ulids
     * @return list<array{ticket_no: string, opened_at: string, title: string, description: string|null, priority: string, device: string|null,
     *     cause: string|null, fixes: list<string>, parts: list<string>, assignee_id: int|null}>
     */
    public function handle(User $user, array $ulids): array
    {
        $tickets = SearchTickets::visibleTo(Ticket::query(), $user)->whereIn('ulid', $ulids)->orderBy('created_at')->orderBy('id')->get();
        // What the technician wrote when finishing the job; notes kept from customers stay out.
        $fixes = TicketEvent::query()->whereIn('ticket_id', $tickets->modelKeys())
            ->where('type', TicketEvent::TYPE_STATUS)->whereIn('to_status', [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED])
            ->where('is_internal', false)->whereNotNull('body')->orderBy('id')->get()->groupBy('ticket_id');
        $parts = TicketRemovedPart::query()->whereIn('ticket_id', $tickets->modelKeys())->orderBy('id')->get()->groupBy('ticket_id');

        return $tickets->map(fn (Ticket $ticket) => [
            'ticket_no' => $ticket->ticket_no,
            'opened_at' => $ticket->created_at->toDateString(),
            'title' => $ticket->title,
            'description' => $ticket->description,
            'priority' => $ticket->priority,
            'device' => trim(implode(' ', array_filter([$ticket->device_name, $ticket->device_brand, $ticket->device_model]))) ?: null,
            'cause' => $ticket->cause,
            'fixes' => ($fixes[$ticket->id] ?? collect())->pluck('body')->values()->all(),
            'parts' => ($parts[$ticket->id] ?? collect())->map(fn (TicketRemovedPart $part) => $part->item_name.($part->problem ? " ({$part->problem})" : ''))->values()->all(),
            'assignee_id' => $ticket->assignee_id,
        ])->values()->all();
    }
}
