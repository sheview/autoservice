<?php

namespace App\Modules\Service\Actions;

use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketNumber;
use Illuminate\Database\Eloquent\Builder;

/**
 * Short ticket rows for other modules (the tickets of a problem and the picker to add them), only
 * those the user can see. Newest first.
 */
class TicketBriefs
{
    public function __construct(private ListCustomers $listCustomers, private Modules $modules) {}

    /**
     * @param  array{ids?: list<int>, ulids?: list<string>, exclude?: list<int>, search?: string, limit?: int}  $criteria
     * @return list<array{id: int, ulid: string, ticket_no: string, title: string, status: string, customer: string|null, created_at: string}>
     */
    public function handle(User $user, array $criteria): array
    {
        $search = trim($criteria['search'] ?? '');

        $tickets = SearchTickets::visibleTo(Ticket::query(), $user)
            ->when(array_key_exists('ids', $criteria), fn (Builder $q) => $q->whereKey($criteria['ids']))
            ->when(array_key_exists('ulids', $criteria), fn (Builder $q) => $q->whereIn('ulid', $criteria['ulids']))
            ->when($criteria['exclude'] ?? [], fn (Builder $q, $ids) => $q->whereKeyNot($ids))
            ->when($search !== '', fn (Builder $q) => $q->where(fn ($q) => $q
                ->where('ticket_no', 'like', '%'.TicketNumber::stored($search).'%')
                ->orWhere('title', 'like', "%{$search}%")
                ->orWhere('device_name', 'like', "%{$search}%")
                ->orWhere('device_serial', 'like', "%{$search}%")))
            ->orderByDesc('id')
            ->when($criteria['limit'] ?? null, fn (Builder $q, $limit) => $q->limit($limit))
            ->get();

        $customers = $tickets->isNotEmpty() && $this->modules->enabled('contract')
            ? array_column($this->listCustomers->handle(withTrashed: true), 'name', 'id') : [];

        return $tickets->map(fn (Ticket $ticket) => [
            ...$ticket->only(['id', 'ulid', 'ticket_no', 'title', 'status']),
            'customer' => $customers[$ticket->customer_id] ?? null,
            'created_at' => $ticket->created_at->toIso8601String(),
        ])->values()->all();
    }
}
