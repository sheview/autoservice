<?php

namespace App\Modules\Service\Support;

use App\Modules\Service\Models\Holiday;
use App\Modules\Service\Models\Ticket;
use Carbon\CarbonInterface;

/**
 * Works out the SLA due times of a ticket from its copied SLA minutes, the service window and
 * the tenant's holidays:
 *
 *   response_due_at = created_at + response_minutes                 (business time)
 *   resolve_due_at  = created_at + resolve_minutes + hold_minutes    (business time)
 *
 * The SLA terms come from the ticket's contract (applyTerms); a job out of contract, or a priority
 * the contract has no SLA for, gets the default SLA (config/sla.php). A ticket without SLA minutes
 * (opened before that) gets no due times.
 */
class TicketSla
{
    private ?SlaCalendar $calendar = null;

    /**
     * Copies the service window and the SLA minutes of the ticket's priority from its contract
     * (null = out of contract), else the defaults, then works out the due times.
     *
     * @param  array{service_window?: string|null, slas?: array<string, array{response_minutes: int, resolve_minutes: int}>}|null  $contract
     */
    public function applyTerms(Ticket $ticket, ?array $contract): void
    {
        $sla = $contract['slas'][$ticket->priority] ?? config("sla.defaults.{$ticket->priority}");

        $ticket->service_window = ($contract['service_window'] ?? null) ?: config('sla.window');
        $ticket->response_minutes = $sla['response_minutes'] ?? null;
        $ticket->resolve_minutes = $sla['resolve_minutes'] ?? null;
        $this->refreshDueDates($ticket);
    }

    public function refreshDueDates(Ticket $ticket): void
    {
        $window = $ticket->service_window;
        $start = $ticket->created_at ?? now();

        $ticket->response_due_at = $window && $ticket->response_minutes !== null
            ? $this->calendar()->addMinutes($start, $ticket->response_minutes, $window)
            : null;

        $ticket->resolve_due_at = $window && $ticket->resolve_minutes !== null
            ? $this->calendar()->addMinutes($start, $ticket->resolve_minutes + $ticket->hold_minutes, $window)
            : null;

        // A moved due time can be missed again, so it may be e-mailed again.
        if ($ticket->isDirty('response_due_at')) {
            $ticket->response_breach_notified_at = null;
        }
        if ($ticket->isDirty('resolve_due_at')) {
            $ticket->resolve_breach_notified_at = null;
        }
    }

    /**
     * Business minutes from $from to $to in the ticket's service window (0 without one).
     */
    public function minutesBetween(Ticket $ticket, CarbonInterface $from, CarbonInterface $to): int
    {
        return $ticket->service_window ? $this->calendar()->minutesBetween($from, $to, $ticket->service_window) : 0;
    }

    private function calendar(): SlaCalendar
    {
        return $this->calendar ??= new SlaCalendar(
            Holiday::query()->pluck('date')->map(fn ($date) => $date->toDateString())
        );
    }
}
