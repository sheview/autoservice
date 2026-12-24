<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;

/**
 * For the Problem module: the tickets of the last RepeatTickets::DAYS that point to a deeper cause,
 * as groups. Either a device (the asset, or a typed serial of one customer) with $repeats tickets or
 * more, or a single critical ticket. Only tickets the user can see; most tickets first.
 */
class TicketsWorthAProblem
{
    public function __construct(private TicketBriefs $briefs) {}

    /**
     * @param  list<int>  $handled  tickets that have a problem already
     * @param  list<int>  $running  those of them whose problem is still running: their device is left out
     * @return list<array{kind: 'repeat'|'critical', count: int, device: string|null, serial: string|null, ticket: array<string, mixed>}>
     */
    public function handle(User $user, int $repeats, array $handled, array $running): array
    {
        $tickets = SearchTickets::visibleTo(Ticket::query(), $user)
            ->whereNotIn('status', [Ticket::STATUS_CANCELLED, Ticket::STATUS_PENDING_REVIEW])
            ->where('created_at', '>=', now()->subDays(RepeatTickets::DAYS))
            ->orderByDesc('id')
            ->get(['id', 'ulid', 'asset_id', 'customer_id', 'device_name', 'device_serial', 'priority']);

        $device = fn (Ticket $ticket) => match (true) {
            $ticket->asset_id !== null => "asset:{$ticket->asset_id}",
            filled($ticket->device_serial) => "serial:{$ticket->customer_id}:".mb_strtolower($ticket->device_serial),
            default => "ticket:{$ticket->id}",
        };
        $handled = array_flip($handled);
        $running = array_flip($running);

        $groups = $tickets->groupBy($device)
            ->reject(fn ($group) => $group->contains(fn (Ticket $ticket) => isset($running[$ticket->id])))
            ->map(fn ($group) => $group->reject(fn (Ticket $ticket) => isset($handled[$ticket->id]))->values())
            ->map(fn ($group) => match (true) {
                $group->count() >= $repeats => ['kind' => 'repeat', 'count' => $group->count(), 'latest' => $group->first()],
                $group->contains('priority', 'critical') => ['kind' => 'critical', 'count' => $group->count(), 'latest' => $group->firstWhere('priority', 'critical')],
                default => null,
            })
            ->filter()
            ->sortByDesc('count')->values();

        $briefs = $groups->isEmpty() ? [] : array_column($this->briefs->handle($user, ['ids' => $groups->pluck('latest.id')->all()]), null, 'id');

        return $groups->map(fn (array $group) => [
            'kind' => $group['kind'],
            'count' => $group['count'],
            'device' => $group['latest']->device_name,
            'serial' => $group['latest']->device_serial,
            'ticket' => $briefs[$group['latest']->id],
        ])->all();
    }
}
