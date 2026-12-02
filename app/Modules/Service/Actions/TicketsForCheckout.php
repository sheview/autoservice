<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketNumber;

/**
 * Open tickets the user may see, as plain arrays, for the issue/loan request form (Asset module):
 * the parts asked for are used on one of them, so their cost goes to that job.
 */
class TicketsForCheckout
{
    public const LIMIT = 30;

    private const FIELDS = ['id', 'ulid', 'ticket_no', 'title', 'customer_id', 'contract_id', 'assignee_id', 'device_serial'];

    /**
     * @param  list<int>|null  $ids  only these (checking that the user may see them); null = search the open ones
     * @return array<int, array{id: int, ulid: string, ticket_no: string, title: string, customer_id: int|null,
     *     contract_id: int|null, assignee_id: int|null, device_serial: string|null, needs_parts_approval: bool}> keyed by id; the last three fill
     *     in a request opened from the ticket (project, borrower, the serial of the unit replaced)
     */
    public function handle(User $user, ?array $ids = null, string $search = ''): array
    {
        return SearchTickets::visibleTo(Ticket::query(), $user)
            ->when($ids !== null, fn ($q) => $q->whereKey($ids), fn ($q) => $q
                ->whereIn('status', Ticket::OPEN_STATUSES)
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                    ->where('ticket_no', 'like', '%'.TicketNumber::stored($search).'%')
                    ->orWhere('title', 'like', "%{$search}%")))
                ->latest('id')
                ->limit(self::LIMIT))
            ->get([...self::FIELDS, 'device_serial_unknown'])
            ->pipe(function ($tickets) {
                $waiting = app(TicketsAwaitingPartsApproval::class)->handle($tickets->modelKeys());

                return $tickets->mapWithKeys(fn (Ticket $ticket) => [$ticket->id => [
                    ...$ticket->only(self::FIELDS),
                    'device_serial' => $ticket->device_serial_unknown ? null : $ticket->device_serial,
                    // The customer pays for parts and has not approved a change yet: none may be sent for.
                    'needs_parts_approval' => isset($waiting[$ticket->id]),
                ]]);
            })
            ->all();
    }
}
