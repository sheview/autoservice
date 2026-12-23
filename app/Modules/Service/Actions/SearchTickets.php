<?php

namespace App\Modules\Service\Actions;

use App\Modules\Asset\Actions\TicketCheckoutState;
use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The ticket list query: the user's scope (visibleTo) + filters + sort.
 */
class SearchTickets
{
    public const SORTABLE = ['ticket_no', 'created_at', 'updated_at', 'resolve_due_at', 'priority'];

    /** "open" = every running status, "all" = everything, or one status */
    public const STATUS_FILTERS = ['open', 'all', ...Ticket::STATUSES];

    public const SLA_FILTERS = ['breached', 'due_soon'];

    /** "due_soon" = the resolve time ends within this many hours. */
    public const DUE_SOON_HOURS = 4;

    /** Priority order for sorting, most urgent first. */
    private const PRIORITY_ORDER = "field(priority, 'critical', 'high', 'medium', 'low')";

    /**
     * @return array{search: string, status: string, priority: string|null, assignee: string|null,
     *     customer_id: int|null, sla: string|null, sort: string, direction: string}
     */
    public static function filtersFrom(Request $request): array
    {
        $assignee = (string) $request->input('assignee', '');

        return [
            'search' => $request->string('search')->trim()->value(),
            // The list opens on running tickets.
            'status' => in_array($request->input('status'), self::STATUS_FILTERS, true) ? $request->input('status') : 'open',
            'priority' => in_array($request->input('priority'), Ticket::PRIORITIES, true) ? $request->input('priority') : null,
            'assignee' => in_array($assignee, ['me', 'none'], true) || ctype_digit($assignee) ? $assignee : null,
            'customer_id' => $request->integer('customer_id') ?: null,
            'sla' => in_array($request->input('sla'), self::SLA_FILTERS, true) ? $request->input('sla') : null,
            // Running tickets whose issue/loan requests are all done: only closing them is left.
            'ready' => $request->boolean('ready') ?: null,
            'sort' => in_array($request->input('sort'), self::SORTABLE, true) ? $request->input('sort') : 'created_at',
            'direction' => $request->input('direction') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /**
     * @param  array<string, mixed>  $filters  from filtersFrom()
     * @return Builder<Ticket>
     */
    public function handle(User $user, array $filters): Builder
    {
        $now = now();
        $search = $filters['search'] ?? '';
        $status = $filters['status'] ?? 'open';
        $assignee = (string) ($filters['assignee'] ?? '');
        $direction = ($filters['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        // SLA filters look at tickets whose clocks are running (not on hold, not done).
        $running = fn (Builder $q) => $q->whereIn('status', [Ticket::STATUS_NEW, Ticket::STATUS_ASSIGNED, Ticket::STATUS_IN_PROGRESS]);

        return self::visibleTo(Ticket::query(), $user)
            ->when($search !== '', fn (Builder $q) => $q->where(fn ($q) => $q
                ->where('ticket_no', 'like', '%'.TicketNumber::stored($search).'%')
                ->orWhere('title', 'like', "%{$search}%")
                ->orWhere('contact_name', 'like', "%{$search}%")))
            // Running jobs, and reports waiting for the helpdesk to look at them.
            ->when($status === 'open', fn (Builder $q) => $q->whereIn('status', [Ticket::STATUS_PENDING_REVIEW, ...Ticket::OPEN_STATUSES]))
            ->when(! in_array($status, ['open', 'all'], true), fn (Builder $q) => $q->where('status', $status))
            ->when($filters['priority'] ?? null, fn (Builder $q, $priority) => $q->where('priority', $priority))
            ->when($assignee === 'me', fn (Builder $q) => $q->where(fn ($q) => self::assignedTo($q, $user, app(RolesWithPermission::class)->of($user))))
            ->when($assignee === 'none', fn (Builder $q) => $q->whereNull('assignee_id'))
            ->when(ctype_digit($assignee), fn (Builder $q) => $q->where('assignee_id', (int) $assignee))
            ->when($filters['customer_id'] ?? null, fn (Builder $q, $id) => $q->where('customer_id', $id))
            ->when($filters['ready'] ?? false, fn (Builder $q) => $q->whereIn('id', app(TicketCheckoutState::class)->ready(
                (clone $q)->whereIn('status', QuickCloseTicket::CLOSABLE)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            )))
            ->when(($filters['sla'] ?? null) === 'breached', fn (Builder $q) => $running($q)->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('responded_at')->where('response_due_at', '<', $now))
                ->orWhere('resolve_due_at', '<', $now)))
            ->when(($filters['sla'] ?? null) === 'due_soon', fn (Builder $q) => $running($q)
                ->whereBetween('resolve_due_at', [$now, $now->copy()->addHours(self::DUE_SOON_HOURS)]))
            // "desc" priority = most urgent first
            ->when(($filters['sort'] ?? null) === 'priority',
                fn (Builder $q) => $q->orderByRaw(self::PRIORITY_ORDER.' '.($direction === 'desc' ? 'asc' : 'desc')),
                fn (Builder $q) => $q->orderBy($filters['sort'] ?? 'created_at', $direction))
            ->orderByDesc('id');
    }

    /**
     * The tickets the user reaches with tickets.view (DataScope): all; their branch, tickets
     * without a branch and those assigned to them; their customer; or their own (reported by
     * them or assigned to them); and in every scope of staff, those given to their department, also
     * once someone there has taken them. Nothing without the permission.
     *
     * @param  Builder<Ticket>  $query
     * @return Builder<Ticket>
     */
    public static function visibleTo(Builder $query, User $user, string $permission = 'tickets.view'): Builder
    {
        $roles = app(RolesWithPermission::class)->of($user);

        return DataScope::constrain($query, $user, $permission,
            branch: fn (Builder $q, ?int $branchId) => $q->where(fn ($q) => $q
                ->whereNull('branch_id')
                ->orWhere(fn ($q) => self::assignedTo($q, $user, $roles))
                ->when($user->department_id, fn ($q, $id) => $q->orWhere('assignee_department_id', $id))
                ->when($branchId, fn ($q, $id) => $q->orWhere('branch_id', $id))),
            customer: 'customer_id',
            own: fn (Builder $q) => $q->where('reported_by', $user->id)->orWhere(fn ($q) => self::assignedTo($q, $user, $roles))
                ->when($user->department_id, fn ($q, $id) => $q->orWhere('assignee_department_id', $id)),
            project: 'contract_id',
        );
    }

    /**
     * Tickets assigned to the user, or given to their department or one of their roles and to no one yet.
     *
     * @param  Builder<Ticket>  $query
     * @param  list<string>  $roles  the user's role names here
     * @return Builder<Ticket>
     */
    public static function assignedTo(Builder $query, User $user, array $roles): Builder
    {
        return $query->where('assignee_id', $user->id)
            ->when($user->department_id, fn (Builder $q, $id) => $q->orWhere(fn (Builder $q) => $q->whereNull('assignee_id')->where('assignee_department_id', $id)))
            ->when($roles !== [], fn (Builder $q) => $q->orWhere(fn (Builder $q) => $q->whereNull('assignee_id')->whereIn('assignee_role', $roles)));
    }
}
