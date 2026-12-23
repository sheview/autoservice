<?php

namespace App\Modules\Platform\CrossTenant;

use App\Modules\Service\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * How much the customer companies use the system, for the platform's home page: numbers only, never
 * a ticket or a person. Reads several companies at once, so it lives here; every query names the
 * companies it counts.
 */
class CompanyUsage
{
    /** The chart shows this many months, ending with this one. */
    public const MONTHS = 12;

    /**
     * Per company: active staff and customer accounts, tickets not closed yet, those past their SLA
     * (as SearchTickets counts them), tickets opened this month, and when the latest was opened.
     *
     * @param  list<int>  $tenantIds
     * @return array<int, array{users: int, open: int, breached: int, opened_month: int, last_ticket_at: string|null}>
     */
    public function perCompany(array $tenantIds): array
    {
        $now = CarbonImmutable::now();
        $marks = fn (array $values) => implode(',', array_fill(0, count($values), '?'));
        $open = [Ticket::STATUS_PENDING_REVIEW, ...Ticket::OPEN_STATUSES];
        $running = [Ticket::STATUS_NEW, Ticket::STATUS_ASSIGNED, Ticket::STATUS_IN_PROGRESS];

        $users = DB::table('users')->whereIn('tenant_id', $tenantIds)->whereNull('deleted_at')->where('is_active', true)
            ->groupBy('tenant_id')->selectRaw('tenant_id, count(*) as total')->pluck('total', 'tenant_id');
        $tickets = $this->tickets($tenantIds)->groupBy('tenant_id')->selectRaw(
            "tenant_id, max(created_at) as last_ticket_at,
            sum(case when status in ({$marks($open)}) then 1 else 0 end) as open_count,
            sum(case when status in ({$marks($running)}) and ((responded_at is null and response_due_at < ?) or resolve_due_at < ?) then 1 else 0 end) as breached_count,
            sum(case when created_at >= ? then 1 else 0 end) as opened_month",
            [...$open, ...$running, $now, $now, $now->startOfMonth()],
        )->get()->keyBy('tenant_id');

        return collect($tenantIds)->mapWithKeys(fn (int $id) => [$id => [
            'users' => (int) ($users[$id] ?? 0),
            'open' => (int) ($tickets[$id]->open_count ?? 0),
            'breached' => (int) ($tickets[$id]->breached_count ?? 0),
            'opened_month' => (int) ($tickets[$id]->opened_month ?? 0),
            'last_ticket_at' => isset($tickets[$id]) ? CarbonImmutable::parse($tickets[$id]->last_ticket_at)->toIso8601String() : null,
        ]])->all();
    }

    /**
     * Tickets opened and closed per month, of these companies together.
     *
     * @param  list<int>  $tenantIds
     * @return array{months: list<string>, opened: list<int>, closed: list<int>}
     */
    public function monthly(array $tenantIds): array
    {
        $first = CarbonImmutable::now()->startOfMonth()->subMonths(self::MONTHS - 1);
        $months = array_map(fn (int $i) => $first->addMonths($i)->format('Y-m'), range(0, self::MONTHS - 1));

        $series = function (string $column) use ($tenantIds, $first, $months): array {
            $counts = $this->tickets($tenantIds)->where($column, '>=', $first)
                ->selectRaw("date_format({$column}, '%Y-%m') as month, count(*) as total")
                ->groupBy('month')->pluck('total', 'month');

            return array_map(fn (string $month) => (int) ($counts[$month] ?? 0), $months);
        };

        return ['months' => $months, 'opened' => $series('created_at'), 'closed' => $series('closed_at')];
    }

    /** @param  list<int>  $tenantIds */
    private function tickets(array $tenantIds): Builder
    {
        return DB::table('tickets')->whereIn('tenant_id', $tenantIds)->whereNull('deleted_at');
    }
}
