<?php

namespace App\Modules\Service\Actions;

use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The breakdowns of the home page, within what the user may see (SearchTickets) and $filters
 * (customer_id, assignee "me"):
 *   status / priority  open tickets (SearchTickets "open") by status and by priority
 *   customers          open tickets of the customers with the most, by status; the rest summed (staff only)
 *   workload           open tickets held by each person, with those past their SLA (staff only)
 *   daily              tickets opened per day over the last weeks (Monday of the first week to today)
 *   sla                tickets responded to / resolved this month and last month, and how many in time
 *   opened             tickets opened this month and last month
 *   oldest_unassigned  when the longest-waiting open ticket nobody holds was opened
 */
class TicketInsights
{
    public const TOP_CUSTOMERS = 5;

    public const TOP_ASSIGNEES = 6;

    /** Weeks of the daily chart, this one included. */
    public const WEEKS = 5;

    /** The statuses an open ticket may have, in the order they are shown. */
    public const OPEN_STATUSES = [Ticket::STATUS_PENDING_REVIEW, ...Ticket::OPEN_STATUSES];

    private const RUNNING = [Ticket::STATUS_NEW, Ticket::STATUS_ASSIGNED, Ticket::STATUS_IN_PROGRESS];

    public function __construct(
        private SearchTickets $search,
        private ListCustomers $customers,
        private UserNames $userNames,
        private Modules $modules,
    ) {}

    /**
     * @param  array{customer_id?: int|null, assignee?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function handle(User $user, array $filters = []): array
    {
        $filters = array_filter($filters);
        // Without the list's ordering: these are grouped counts.
        $open = fn (): Builder => $this->search->handle($user, ['status' => 'open'] + $filters)->reorder();
        $all = fn (): Builder => $this->search->handle($user, ['status' => 'all'] + $filters)->reorder();
        $staff = $user->customer_id === null;
        $now = CarbonImmutable::now();
        $month = $now->startOfMonth();

        $byStatus = $open()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byPriority = $open()->selectRaw('priority, count(*) as total')->groupBy('priority')->pluck('total', 'priority');
        $oldest = $open()->whereNull('assignee_id')->min('created_at');

        return [
            'status' => array_combine(self::OPEN_STATUSES, array_map(fn ($s) => (int) ($byStatus[$s] ?? 0), self::OPEN_STATUSES)),
            'priority' => array_combine(Ticket::PRIORITIES, array_map(fn ($p) => (int) ($byPriority[$p] ?? 0), Ticket::PRIORITIES)),
            // One customer picked (or a customer account): nothing to compare.
            'customers' => $staff && empty($filters['customer_id']) ? $this->byCustomer($open) : null,
            'workload' => $staff && ($filters['assignee'] ?? null) !== 'me' ? $this->workload($open, $now) : null,
            'daily' => $this->daily($all, $now),
            'sla' => [
                'this' => $this->sla($all, $month, $now),
                'last' => $this->sla($all, $month->subMonth(), $month),
            ],
            'opened' => [
                'this' => $all()->where('created_at', '>=', $month)->count(),
                'last' => $all()->where('created_at', '>=', $month->subMonth())->where('created_at', '<', $month)->count(),
            ],
            'oldest_unassigned' => $oldest === null ? null : CarbonImmutable::parse($oldest)->toIso8601String(),
        ];
    }

    /**
     * @param  callable(): Builder  $open
     * @return array{rows: list<array{id: int|null, name: string|null, total: int, status: array<string, int>}>,
     *     others: array{count: int, total: int, status: array<string, int>}|null}
     */
    private function byCustomer(callable $open): array
    {
        $rows = $open()->selectRaw('customer_id, status, count(*) as total')->groupBy('customer_id', 'status')->get()
            ->groupBy(fn ($row) => (int) $row->customer_id)
            ->map(fn ($rows, $id) => [
                'id' => $id ?: null,
                'total' => (int) $rows->sum('total'),
                'status' => $this->statusCounts($rows->pluck('total', 'status')->all()),
            ])
            ->sortByDesc('total')
            ->values();

        $names = $this->modules->enabled('contract') ? collect($this->customers->handle(withTrashed: true))->pluck('name', 'id') : collect();
        $top = $rows->take(self::TOP_CUSTOMERS)->map(fn (array $row) => ['name' => $row['id'] !== null ? ($names[$row['id']] ?? null) : null] + $row);
        $rest = $rows->slice(self::TOP_CUSTOMERS);

        return [
            'rows' => $top->values()->all(),
            'others' => $rest->isEmpty() ? null : [
                'count' => $rest->count(),
                'total' => (int) $rest->sum('total'),
                'status' => array_map(fn ($s) => (int) $rest->sum(fn ($row) => $row['status'][$s]), array_combine(self::OPEN_STATUSES, self::OPEN_STATUSES)),
            ],
        ];
    }

    /**
     * @param  callable(): Builder  $open
     * @return list<array{id: int, name: string|null, total: int, breached: int}>
     */
    private function workload(callable $open, CarbonImmutable $now): array
    {
        $running = implode(',', array_fill(0, count(self::RUNNING), '?'));
        $rows = $open()->whereNotNull('assignee_id')
            ->selectRaw('assignee_id, count(*) as total')
            // As SearchTickets' "breached": a running clock past its response or resolve time.
            ->selectRaw("sum(case when status in ({$running}) and ((responded_at is null and response_due_at < ?) or resolve_due_at < ?) then 1 else 0 end) as breached",
                [...self::RUNNING, $now, $now])
            ->groupBy('assignee_id')
            ->orderByDesc('total')
            ->orderBy('assignee_id')
            ->limit(self::TOP_ASSIGNEES)
            ->get();
        $names = $this->userNames->handle($rows->pluck('assignee_id')->map(fn ($id) => (int) $id)->all());

        return $rows->map(fn ($row) => [
            'id' => (int) $row->assignee_id,
            'name' => $names[(int) $row->assignee_id] ?? null,
            'total' => (int) $row->total,
            'breached' => (int) $row->breached,
        ])->all();
    }

    /**
     * @param  callable(): Builder  $all
     * @return array{from: string, counts: list<int>}
     */
    private function daily(callable $all, CarbonImmutable $now): array
    {
        $from = $now->startOfWeek(CarbonImmutable::MONDAY)->subWeeks(self::WEEKS - 1)->startOfDay();
        $counts = $all()->where('created_at', '>=', $from)
            ->selectRaw('date(created_at) as d, count(*) as total')
            ->groupBy('d')
            ->pluck('total', 'd');
        $days = (int) $from->diffInDays($now->startOfDay()) + 1;

        return [
            'from' => $from->toDateString(),
            'counts' => array_map(fn (int $i) => (int) ($counts[$from->addDays($i)->toDateString()] ?? 0), range(0, $days - 1)),
        ];
    }

    /**
     * @param  callable(): Builder  $all
     * @return array{response: array{on_time: int, total: int}, resolve: array{on_time: int, total: int}}
     */
    private function sla(callable $all, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $clock = function (string $done, string $due) use ($all, $from, $to): array {
            $row = $all()->where($done, '>=', $from)->where($done, '<', $to)->whereNotNull($due)
                ->selectRaw("count(*) as total, count(case when {$done} <= {$due} then 1 end) as on_time")
                ->first();

            return ['on_time' => (int) $row->on_time, 'total' => (int) $row->total];
        };

        return ['response' => $clock('responded_at', 'response_due_at'), 'resolve' => $clock('resolved_at', 'resolve_due_at')];
    }

    /**
     * @param  array<string, int|string>  $counts  status => count
     * @return array<string, int> every open status
     */
    private function statusCounts(array $counts): array
    {
        return array_combine(self::OPEN_STATUSES, array_map(fn ($s) => (int) ($counts[$s] ?? 0), self::OPEN_STATUSES));
    }
}
