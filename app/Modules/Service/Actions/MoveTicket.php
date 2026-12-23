<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Actions\SendAlert;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Events\TicketStatusChanged;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Support\TicketSla;
use App\Modules\Service\Support\TicketViewLink;
use App\Modules\Service\Support\TicketWorkflow;
use App\Modules\Survey\Actions\AnswerTicketSurvey;
use App\Modules\Survey\Actions\CreateTicketSurvey;
use App\Modules\Survey\Actions\ResetTicketSurvey;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a ticket along TicketWorkflow (start, hold, resolve, approve, reject, cancel) and keeps
 * the SLA clock right:
 *   - "start" needs the device's warranty checked (CheckTicketWarranty), taken from the asset
 *     register when nobody checked it and the device has a warranty date (AssetWarranty)
 *   - the first "start" is the response time (responded_at)
 *   - "hold" stops the resolve clock; leaving hold adds the business minutes spent on hold to
 *     hold_minutes and moves resolve_due_at
 *   - "reject" (the fix was not good enough) clears resolved_at; the resolve clock kept running
 * $withoutWarranty: a job with no device to repair (a delivery, ResolveCheckedOutTicket) starts unchecked.
 *   - "resolve" closes the job (resolved_at and closed_at); "approve" / "reject" are only left for
 *     tickets still waiting for approval from before
 * $rating: the customer's score, given as they sign it off on the technician's phone ("resolve",
 * QuickCloseTicket) or close a ticket left waiting ("approve"): saved with the move (Survey module).
 * "reject" clears a score given at sign-off: it was of a job that was not done.
 */
class MoveTicket
{
    public function __construct(
        private TicketSla $sla,
        private RecordTicketEvent $recordEvent,
        private NotifyTicketEvent $notify,
        private Modules $modules,
        private CreateTicketSurvey $createSurvey,
    ) {}

    /**
     * @param  array{score: int, comment?: string|null, name?: string|null, on_site?: bool}|null  $rating
     */
    public function handle(Ticket $ticket, string $action, User $actor, ?string $comment = null, bool $withoutWarranty = false, ?array $rating = null): Ticket
    {
        if (! TicketWorkflow::allows($ticket, $action)) {
            throw ValidationException::withMessages(['action' => __('service.tickets.not_allowed')]);
        }
        // Whether the repair is a warranty claim decides how the job is done: check it first. A
        // registered device with a warranty date answers it by itself; anything else is checked by hand.
        if ($action === 'start' && $ticket->warranty_checked_at === null && ! $withoutWarranty) {
            $found = app(AssetWarranty::class)->handle($ticket);
            if ($found === null) {
                throw ValidationException::withMessages(['action' => __('service.tickets.warranty_first')]);
            }
            $ticket = app(CheckTicketWarranty::class)->handle($ticket, $actor, $found['status'], $found['expires_on'], fromAsset: true);
        }
        // The repair report (cause, who approved it at the customer) is filled in before the job is done.
        if (in_array($action, ['resolve', 'approve'], true) && (blank($ticket->cause) || blank($ticket->approver_name))) {
            throw ValidationException::withMessages(['action' => __('service.tickets.report_first')]);
        }
        if (in_array($action, TicketWorkflow::NEEDS_COMMENT, true) && blank($comment)) {
            throw ValidationException::withMessages(['comment' => __('service.tickets.reason_required')]);
        }

        return DB::transaction(function () use ($ticket, $action, $actor, $comment, $rating) {
            $now = now();
            $from = $ticket->status;

            if ($from === Ticket::STATUS_ON_HOLD && $ticket->on_hold_since !== null) {
                $ticket->hold_minutes += $this->sla->minutesBetween($ticket, $ticket->on_hold_since, $now);
                $ticket->on_hold_since = null;
                $this->sla->refreshDueDates($ticket);
            }

            $ticket->status = TicketWorkflow::ACTIONS[$action]['to'];
            // A job given to a department or a role is taken by whoever of it starts the work. It stays
            // the department's: the others in it can still see it.
            if ($action === 'start' && $ticket->assignee_id === null
                && (($ticket->assignee_department_id !== null && $ticket->assignee_department_id === $actor->department_id)
                    || ($ticket->assignee_role !== null && in_array($ticket->assignee_role, app(RolesWithPermission::class)->of($actor), true)))) {
                $ticket->assignee_id = $actor->id;
                $ticket->assignee_role = null;
            }

            match ($action) {
                'start' => $ticket->responded_at ??= $now,
                'hold' => $ticket->on_hold_since = $now,
                'resolve' => [$ticket->resolved_at, $ticket->closed_at] = [$now, $now],
                'approve' => $ticket->closed_at = $now,
                'reject' => $ticket->resolved_at = null,
                'cancel' => $ticket->cancelled_at = $now,
            };

            $ticket->save();

            // Moving the job on means what came back through its links was looked at.
            if (in_array($action, ['resolve', 'approve'], true)) {
                app(ReviewFieldReports::class)->handle($ticket, $actor);
            }

            $this->recordEvent->handle($ticket, TicketEvent::TYPE_STATUS, $actor, [
                'from_status' => $from,
                'to_status' => $ticket->status,
                'body' => filled($comment) ? $comment : null,
            ]);

            // Tell the customer (or whoever followed the job) and the reporter (QR form) it is done.
            if ($action === 'resolve') {
                app(NotifyCustomer::class)->handle($ticket, 'done');
                $this->notify->handle($ticket, 'resolved', $actor);
                app(SendAlert::class)->handle('ticket_resolved', [
                    'no' => $ticket->ticket_no,
                    'title' => $ticket->title,
                    'actor' => $actor->name,
                ], TicketViewLink::url($ticket));
            }

            // The job is closed: ask the customer how it went (Survey module), or record what they
            // said as they signed it off.
            if ($this->modules->enabled('survey')) {
                if (in_array($action, ['resolve', 'approve'], true)) {
                    $survey = $this->createSurvey->handle(
                        $ticket->only(['id', 'ulid', 'ticket_no', 'title', 'customer_id', 'assignee_id', 'reported_by']),
                        $actor,
                    );
                    if ($rating !== null && ! $survey->isAnswered()) {
                        app(AnswerTicketSurvey::class)->handle($survey, $rating, $actor);
                    }
                }
                if ($action === 'reject') {
                    app(ResetTicketSurvey::class)->handle($ticket->id);
                }
            }

            // E.g. the company that forwarded the job follows it; closed, what was handed out for it is received.
            TicketStatusChanged::dispatch($ticket, $from, $actor->name, $actor->id);

            return $ticket;
        });
    }
}
