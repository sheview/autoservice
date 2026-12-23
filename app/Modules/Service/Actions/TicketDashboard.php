<?php

namespace App\Modules\Service\Actions;

use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Identity\Actions\DepartmentsWithPermission;
use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketSlaState;

/**
 * The ticket figures of the home page, within what the user may see (SearchTickets), for the
 * Platform module's dashboard: the counts of the cards, and the open tickets to keep an eye on
 * (running ones whose resolve time ends soonest or has passed first, then by priority).
 * $filters narrows everything to a customer (customer_id) and/or the user's own work (assignee "me");
 * "unassigned" ignores "me" (it is the tickets nobody holds yet).
 */
class TicketDashboard
{
    public const RECENT = 6;

    public function __construct(
        private SearchTickets $search,
        private ListCustomers $customers,
        private UserNames $userNames,
        private RolesWithPermission $roles,
        private Modules $modules,
    ) {}

    /**
     * @param  array{customer_id?: int|null, assignee?: string|null}  $filters
     * @return array{open: int, mine: int, unassigned: int, breached: int, due_soon: int, due_soon_hours: int,
     *     recent: list<array<string, mixed>>}
     */
    public function handle(User $user, array $filters = []): array
    {
        $filters = array_filter($filters);
        $count = fn (array $more) => $this->search->handle($user, $more + $filters + ['status' => 'open'])->count();
        // Assigned to me while that is the user's job; otherwise everything open that they can see.
        $works = $user->customer_id === null && ! $user->can('tickets.assign');
        $running = "'".implode("','", [Ticket::STATUS_NEW, Ticket::STATUS_ASSIGNED, Ticket::STATUS_IN_PROGRESS])."'";

        $recent = $this->search->handle($user, ['status' => 'open'] + $filters + ($works ? ['assignee' => 'me'] : []))
            ->reorder()
            // Running clocks first, the soonest (or longest passed) resolve time first; then the most urgent.
            ->orderByRaw("case when status in ({$running}) and resolve_due_at is not null then 0 else 1 end")
            ->orderByRaw('resolve_due_at is null')
            ->orderBy('resolve_due_at')
            ->orderByRaw("field(priority, 'critical', 'high', 'medium', 'low')")
            ->orderByDesc('id')
            ->limit(self::RECENT)
            ->get();

        $customers = $this->modules->enabled('contract') ? collect($this->customers->handle(withTrashed: true))->pluck('name', 'id') : collect();
        $names = $this->userNames->handle($recent->pluck('assignee_id')->all());
        $roles = $this->roles->labels($recent->pluck('assignee_role')->all());
        $departments = app(DepartmentsWithPermission::class)->names($recent->pluck('assignee_department_id')->all());

        return [
            'open' => $count([]),
            'mine' => $count(['assignee' => 'me']),
            'unassigned' => $count(['assignee' => 'none']),
            'breached' => $count(['sla' => 'breached']),
            'due_soon' => $count(['sla' => 'due_soon']),
            'due_soon_hours' => SearchTickets::DUE_SOON_HOURS,
            'recent' => $recent->map(fn (Ticket $ticket) => [
                ...$ticket->only(['ulid', 'ticket_no', 'title', 'status', 'priority']),
                'customer' => $customers[$ticket->customer_id] ?? null,
                'assignee' => $ticket->assignee_id !== null ? ($names[$ticket->assignee_id] ?? null)
                    : ($departments[$ticket->assignee_department_id] ?? $roles[$ticket->assignee_role] ?? null),
                'sla' => TicketSlaState::of($ticket),
                'resolve_due_at' => $ticket->resolve_due_at?->toIso8601String(),
                'created_at' => $ticket->created_at->toIso8601String(),
            ])->all(),
        ];
    }
}
