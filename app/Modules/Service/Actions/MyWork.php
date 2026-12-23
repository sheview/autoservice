<?php

namespace App\Modules\Service\Actions;

use App\Modules\Asset\Actions\CheckoutsHandled;
use App\Modules\Asset\Actions\CheckoutsToApprove;
use App\Modules\Asset\Actions\CheckoutsToHandOut;
use App\Modules\Asset\Actions\LoansDueFor;
use App\Modules\Asset\Actions\TicketCheckoutState;
use App\Modules\Contract\Actions\ContractMilestones;
use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\PurchasesToCollect;
use App\Modules\Inventory\Actions\PurchasesToHandle;
use App\Modules\Maintenance\Actions\MyPmWork;
use App\Modules\Platform\CrossTenant\SharedPurchases;
use App\Modules\Platform\CrossTenant\SharedRequests;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Models\PersonalEvent;
use App\Modules\Service\Models\Ticket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A person's "my work": the tickets they are assigned (on their appointment day, else when the
 * fix is due, else when opened), the PM work orders they are given (with how far along), what they borrowed and must give back,
 * the issue/loan requests waiting for a decision (whoever may approve, e.g. purchasing) and, once approved, to hand out (the approver),
 * what they asked of another company of the group (until received) and borrowed there (until given back),
 * what was bought for their jobs or asked for by them and is in stock, to take out,
 * the purchase requests waiting on them (to approve; to order, receive and register for purchasing), their own appointments, and the days the contracts they may see start and end — on a month calendar, and as a to-do list of what
 * is still open (overdue / today / this week / later); plus the requests they decided on that are finished ("done").
 * Dates are days in the app's time zone (Y-m-d), so the page needs no time zone sums.
 */
class MyWork
{
    public function __construct(
        private LoansDueFor $loansDueFor,
        private ContractMilestones $contractMilestones,
        private MyPmWork $myPmWork,
        private Modules $modules,
    ) {}

    /**
     * @param  CarbonImmutable  $from  first day shown on the calendar
     * @param  CarbonImmutable  $to  last day shown on the calendar
     * @return array{events: list<array<string, mixed>>, todo: list<array<string, mixed>>, done: list<array<string, mixed>>}
     */
    public function handle(User $user, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $day = fn ($at) => $at?->timezone($tz)->toDateString();
        $time = fn ($at) => $at?->timezone($tz)->format('H:i');

        // Theirs, and those given to their department or one of their roles that no one has taken yet.
        $tickets = Ticket::query()
            ->where(fn ($q) => SearchTickets::assignedTo($q, $user, app(RolesWithPermission::class)->of($user)))
            ->where('status', '!=', Ticket::STATUS_CANCELLED)
            ->where(fn ($q) => $q
                ->whereIn('status', Ticket::OPEN_STATUSES)
                ->orWhereBetween('appointment_at', [$from, $to->endOfDay()])
                ->orWhereBetween('resolve_due_at', [$from, $to->endOfDay()]))
            ->get()
            ->map(function (Ticket $ticket) use ($day, $time, $today, $user) {
                $at = $ticket->appointment_at ?? $ticket->resolve_due_at ?? $ticket->created_at;
                $open = in_array($ticket->status, Ticket::OPEN_STATUSES, true);

                return [
                    'key' => "ticket-{$ticket->id}",
                    'kind' => 'ticket',
                    'title' => "{$ticket->ticket_no} {$ticket->title}",
                    'date' => $day($at),
                    'time' => $time($at),
                    'when' => $ticket->appointment_at ? 'appointment' : ($ticket->resolve_due_at ? 'due' : 'opened'),
                    'status' => $ticket->status,
                    'priority' => $ticket->priority,
                    'open' => $open,
                    'overdue' => $open && $at->lt($today),
                    'href' => route('service.tickets.show', $ticket),
                    // Straight to the one-page close while the job can still be closed there.
                    'close_href' => in_array($ticket->status, QuickCloseTicket::CLOSABLE, true) && $user->can('resolve', $ticket)
                        ? route('service.tickets.close', $ticket) : null,
                ];
            });
        $openIds = $tickets->where('open', true)->map(fn (array $item) => (int) substr($item['key'], strlen('ticket-')))->values()->all();
        // Running ones whose issue/loan requests are all done: only closing them is left ("ready to close").
        $ready = $this->modules->enabled('asset') ? app(TicketCheckoutState::class)->ready($tickets
            ->filter(fn (array $item) => in_array($item['status'], QuickCloseTicket::CLOSABLE, true))
            ->map(fn (array $item) => (int) substr($item['key'], strlen('ticket-')))->values()->all()) : [];
        $tickets = $tickets->map(fn (array $item) => $item + ['ready' => in_array((int) substr($item['key'], strlen('ticket-')), $ready, true)]);

        $loans = $this->modules->enabled('asset')
            ? collect($this->loansDueFor->handle($user->id, $to))->map(fn (array $loan) => [
                'key' => "loan-{$loan['id']}",
                'kind' => 'loan',
                'title' => "{$loan['item_name']} ({$loan['qty']} {$loan['unit']})",
                'date' => $loan['due'],
                'time' => null,
                'when' => 'return',
                'status' => null,
                'priority' => null,
                'open' => true,
                'overdue' => $loan['due'] < $today->toDateString(),
                'href' => route('asset.requests.show', $loan['request_ulid']),
            ])
            : collect();

        // Approved requests still to hand out, on the day they are needed: for whoever hands things out.
        $handOuts = $this->modules->enabled('asset')
            ? collect(app(CheckoutsToHandOut::class)->handle($user))->map(fn (array $request) => [
                'key' => "hand-out-{$request['id']}",
                'kind' => 'hand_out',
                'title' => trim($request['request_no'].' '.($request['borrower'] ?? '')),
                'date' => $request['date'],
                'time' => null,
                'when' => $request['needed'] ? 'needed' : 'approved',
                'status' => null,
                'priority' => null,
                'open' => true,
                'overdue' => $request['needed'] && $request['date'] < $today->toDateString(),
                'notes' => $request['items'],
                'href' => route('asset.requests.show', $request['ulid']),
            ])
            : collect();

        // Requests waiting for a decision, as soon as they are sent: for everyone who may approve them.
        $toApprove = $this->modules->enabled('asset')
            ? collect(app(CheckoutsToApprove::class)->handle($user))->map(fn (array $request) => [
                'key' => "approve-{$request['id']}",
                'kind' => 'approve',
                'title' => trim($request['request_no'].' '.($request['borrower'] ?? '')),
                'date' => $request['date'],
                'time' => null,
                'when' => $request['needed'] ? 'needed' : 'sent',
                'status' => null,
                'priority' => null,
                'open' => true,
                'overdue' => $request['needed'] && $request['date'] < $today->toDateString(),
                'notes' => $request['items'],
                'href' => route('asset.requests.show', $request['ulid']),
            ])
            : collect();

        // What they asked of another company of the group: waiting for its decision, or approved and
        // still to be received; and what they borrowed there and must give back.
        $elsewhere = $this->modules->enabled('asset') ? app(SharedRequests::class)->waitingFor($user) : ['requests' => [], 'loans' => []];
        $shared = collect($elsewhere['requests'])->map(fn (array $request) => [
            'key' => "shared-{$request['id']}",
            'kind' => 'shared',
            'title' => trim("{$request['request_no']} ({$request['company']}) ".($request['ticket_no'] ?? '')),
            'date' => $request['date'],
            'time' => null,
            'when' => "shared_{$request['step']}",
            'status' => null,
            'priority' => null,
            'open' => true,
            'overdue' => $request['needed'] && $request['date'] < $today->toDateString(),
            'notes' => $request['items'],
            'href' => route('asset.requests.index').'#shared-'.$request['id'],
        ]);
        $loans = $loans->concat(collect($elsewhere['loans'])
            ->filter(fn (array $loan) => $loan['due'] <= $to->toDateString())
            ->map(fn (array $loan) => [
                'key' => "shared-loan-{$loan['key']}",
                'kind' => 'loan',
                'title' => "{$loan['item_name']} ({$loan['qty']} {$loan['unit']}) · {$loan['company']}",
                'date' => $loan['due'],
                'time' => null,
                'when' => 'return',
                'status' => null,
                'priority' => null,
                'open' => true,
                'overdue' => $loan['due'] < $today->toDateString(),
                'href' => route('asset.requests.index').'#shared-'.$loan['link_id'],
            ]));

        // Purchase requests waiting on them: to decide on (approvers), to order / receive / register (purchasing).
        $purchases = $this->modules->enabled('inventory')
            ? collect(app(PurchasesToHandle::class)->handle($user))->map(fn (array $request) => [
                'key' => "purchase-{$request['id']}",
                'kind' => 'purchase',
                'title' => "{$request['pr_no']} {$request['title']}",
                'date' => $request['date'],
                'time' => null,
                'when' => "purchase_{$request['step']}",
                'status' => null,
                'priority' => null,
                'open' => true,
                'overdue' => $request['needed'] && $request['date'] < $today->toDateString(),
                'href' => route('inventory.purchase-requests.show', $request['ulid']),
            ])
            : collect();

        // Bought for their jobs (or asked for by them) and in stock: to take out, on the ticket.
        $collect = $this->toCollect($user, $openIds);

        // Only the owner's: personal events are never read for anyone else.
        $personal = PersonalEvent::query()
            ->where('user_id', $user->id)
            ->where('starts_at', '<=', $to->endOfDay())
            ->where(fn ($q) => $q->where('starts_at', '>=', $from)->orWhere('ends_at', '>=', $from))
            ->orderBy('starts_at')
            ->get()
            ->map(fn (PersonalEvent $event) => [
                'key' => "personal-{$event->id}",
                'kind' => 'personal',
                'id' => $event->id,
                'title' => $event->title,
                'date' => $day($event->starts_at),
                'end_date' => $day($event->ends_at),
                'time' => $event->all_day ? null : $time($event->starts_at),
                'end_time' => $event->all_day ? null : $time($event->ends_at),
                'all_day' => $event->all_day,
                'notes' => $event->notes,
                'when' => 'personal',
                'status' => null,
                'priority' => null,
                'open' => $event->starts_at->gte($today),
                'overdue' => false,
                'href' => null,
            ]);

        // The days the contracts they may see start and end: on the calendar only, nothing to do.
        $contracts = $this->modules->enabled('contract')
            ? collect($this->contractMilestones->handle($user, $from, $to))->map(fn (array $contract) => [
                'key' => "contract-{$contract['milestone']}-{$contract['id']}",
                'kind' => 'contract',
                'title' => $contract['contract_no'].' '.($contract['customer'] ?? $contract['title']),
                'date' => $contract['date'],
                'time' => null,
                'when' => "contract_{$contract['milestone']}",
                'status' => null,
                'priority' => null,
                'open' => false,
                'overdue' => false,
                'notes' => $contract['title'],
                'href' => $contract['href'],
            ])
            : collect();

        // PM work orders still to do, on their appointment (else due) day, with the equipment done so far.
        $pm = $this->modules->enabled('maintenance')
            ? collect($this->myPmWork->handle($user))->map(fn (array $visit) => [
                'key' => "pm-{$visit['id']}",
                'kind' => 'pm',
                'title' => trim($visit['visit_no'].' '.($visit['customer'] ?? $visit['title'] ?? '')),
                'date' => $visit['date'],
                'time' => null,
                'when' => 'pm',
                'status' => $visit['status'],
                'priority' => null,
                'open' => true,
                'overdue' => $visit['overdue'],
                'notes' => $visit['title'],
                'progress' => ['done' => $visit['done'], 'total' => $visit['items']],
                'href' => $visit['href'],
            ])
            : collect();

        $all = $tickets->concat($collect)->concat($pm)->concat($toApprove)->concat($shared)->concat($purchases)->concat($handOuts)->concat($loans)->concat($personal)->concat($contracts);

        // Finished requests they decided on: a list of their own, to look back on (not on the calendar).
        $done = $this->modules->enabled('asset')
            ? collect(app(CheckoutsHandled::class)->handle($user))->map(fn (array $request) => [
                'key' => "done-{$request['id']}",
                'kind' => 'done',
                'title' => trim($request['request_no'].' '.($request['borrower'] ?? '')),
                'date' => $request['date'],
                'time' => null,
                'when' => 'finished',
                'status' => $request['status'],
                'priority' => null,
                'open' => false,
                'overdue' => false,
                'href' => route('asset.requests.show', $request['ulid']),
            ])
            : collect();
        $inRange = fn (array $e) => $e['date'] >= $from->toDateString() && $e['date'] <= $to->toDateString();

        return [
            'events' => $all->filter($inRange)->sortBy(fn (array $e) => $e['date'].' '.($e['time'] ?? '00:00'))->values()->all(),
            // Still to do, whatever the month shown: open tickets and loans, and coming appointments.
            'todo' => $all->filter(fn (array $e) => $e['open'] && ($e['kind'] !== 'personal' || $e['date'] >= $today->toDateString()))
                ->sortBy(fn (array $e) => $e['date'].' '.($e['time'] ?? '00:00'))
                ->values()
                ->all(),
            'done' => $done->values()->all(),
        ];
    }

    /**
     * Goods bought and in stock, here or at the central purchaser: for the user's open tickets, or
     * asked for by them (not for a job closed since). Leads to the ticket, where one press takes them out.
     *
     * @param  list<int>  $ticketIds  the user's open tickets
     * @return Collection<int, array<string, mixed>>
     */
    private function toCollect(User $user, array $ticketIds): Collection
    {
        if (! $this->modules->enabled('inventory') || ! $this->modules->enabled('asset')
            || ! ($user->can('asset-checkouts.request') || $user->can('asset-checkouts.create'))) {
            return collect();
        }
        $goods = collect(app(PurchasesToCollect::class)->handle($user->id, $ticketIds))
            ->map(fn (array $row) => $row + ['key' => "collect-{$row['id']}", 'company' => null])
            ->concat(array_map(fn (array $row) => $row + ['key' => "collect-shared-{$row['link']}", 'ulid' => null], app(SharedPurchases::class)->toCollect($user, $ticketIds)));
        $named = $goods->pluck('ticket_id')->filter()->unique()->values()->all();
        $open = $named === [] ? collect() : SearchTickets::visibleTo(Ticket::query(), $user)
            ->whereKey($named)->whereIn('status', Ticket::OPEN_STATUSES)->get(['id', 'ulid', 'ticket_no'])->keyBy('id');

        return $goods->filter(fn (array $row) => $row['ticket_id'] === null || $open->has($row['ticket_id']))
            ->map(function (array $row) use ($open) {
                $ticket = $open->get($row['ticket_id']);

                return [
                    'key' => $row['key'],
                    'kind' => 'collect',
                    'title' => trim("{$row['item_name']} × {$row['qty']} {$row['unit']}"),
                    'date' => $row['received_on'] ?? CarbonImmutable::now(config('app.timezone'))->toDateString(),
                    'time' => null,
                    'when' => 'collect',
                    'status' => null,
                    'priority' => null,
                    'open' => true,
                    'overdue' => false,
                    'notes' => collect([$row['pr_no'], $ticket?->ticket_no, $row['company']])->filter()->implode(' · '),
                    'href' => match (true) {
                        $ticket !== null => route('service.tickets.show', $ticket).'#collect',
                        $row['ulid'] !== null => route('inventory.purchase-requests.show', $row['ulid']),
                        default => route('service.tickets.index'),
                    },
                ];
            })->values();
    }
}
