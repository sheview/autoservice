<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Marks done (resolved) a running ticket whose issue/loan requests are all finished
 * (TicketCheckoutState "ready"): the report says what was handed out on which requests and who
 * received it, and the customer's side is the receiver unless someone is named already. A ticket
 * of deliveries only (no repair: nothing handed out but to deliver work or as a project spare)
 * needs no warranty check, there being no device; any other still does, as any job.
 * Whoever confirms jobs then confirms it as usual.
 */
class ResolveCheckedOutTicket
{
    public function __construct(private SaveRepairReport $saveReport, private MoveTicket $moveTicket) {}

    /** @param  array{ready: bool, delivery: bool, requests: list<string>, receivers: list<string>}  $state */
    public function handle(Ticket $ticket, User $actor, array $state): Ticket
    {
        if (! $state['ready'] || ! in_array($ticket->status, QuickCloseTicket::CLOSABLE, true)) {
            throw ValidationException::withMessages(['ticket' => __('service.delivered.not_ready', ['no' => $ticket->ticket_no])]);
        }

        return DB::transaction(function () use ($ticket, $actor, $state) {
            $receivers = implode(', ', $state['receivers']);
            $line = __($state['delivery'] ? 'service.delivered.report' : 'service.delivered.report_used', ['requests' => implode(', ', $state['requests'])])
                .($receivers !== '' ? ' '.__('service.delivered.received_by', ['names' => $receivers]) : '');
            $this->saveReport->handle($ticket, $actor, [
                'cause' => filled($ticket->cause) ? $ticket->cause."\n".$line : $line,
                'extra_cost' => $ticket->extra_cost,
                'approver_name' => $ticket->approver_name ?: ($receivers !== '' ? $receivers : $actor->name),
            ]);

            $ticket = $ticket->fresh();
            if ($ticket->status !== Ticket::STATUS_IN_PROGRESS) {
                $ticket = $this->moveTicket->handle($ticket, 'start', $actor, withoutWarranty: $state['delivery']);
            }

            return $this->moveTicket->handle($ticket, 'resolve', $actor);
        });
    }
}
