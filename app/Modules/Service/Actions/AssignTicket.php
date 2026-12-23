<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Actions\DepartmentsWithPermission;
use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use Illuminate\Validation\ValidationException;

/**
 * Gives an open ticket to a user, to a department or to a role (everyone in it sees the job and may
 * take it; whoever starts it becomes the assignee, MoveTicket), or takes it back with none of them.
 * A "new" ticket becomes "assigned".
 */
class AssignTicket
{
    public function __construct(
        private RecordTicketEvent $recordEvent,
        private UserNames $userNames,
        private NotifyTicketEvent $notify,
        private RolesWithPermission $roles,
        private DepartmentsWithPermission $departments,
    ) {}

    public function handle(Ticket $ticket, ?int $assigneeId, User $actor, ?string $role = null, ?int $departmentId = null): Ticket
    {
        if (! in_array($ticket->status, Ticket::OPEN_STATUSES, true)) {
            throw ValidationException::withMessages(['assignee_id' => __('service.tickets.not_open')]);
        }

        // Already theirs: nothing changes, and it stays their department's if it was given to one.
        if ($assigneeId !== null && (int) $ticket->assignee_id === $assigneeId) {
            return $ticket;
        }

        $from = $ticket->status;
        $ticket->assignee_id = $assigneeId;
        // A person, or else a department, or else a role: only one of them.
        $ticket->assignee_department_id = $assigneeId === null ? $departmentId : null;
        $ticket->assignee_role = $assigneeId === null && $departmentId === null ? $role : null;
        $given = $assigneeId !== null || $departmentId !== null || $ticket->assignee_role !== null;
        if ($given && $ticket->status === Ticket::STATUS_NEW) {
            $ticket->status = Ticket::STATUS_ASSIGNED;
        } elseif (! $given && $ticket->status === Ticket::STATUS_ASSIGNED) {
            $ticket->status = Ticket::STATUS_NEW;
        }

        if (! $ticket->isDirty()) {
            return $ticket;
        }

        $ticket->save();

        $this->recordEvent->handle($ticket, TicketEvent::TYPE_ASSIGNED, $actor, [
            'from_status' => $from,
            'to_status' => $ticket->status,
            'body' => match (true) {
                $assigneeId !== null => $this->userNames->handle([$assigneeId])[$assigneeId] ?? null,
                $departmentId !== null => __('service.tickets.assigned_department', ['department' => $this->departments->names([$departmentId])[$departmentId]]),
                $ticket->assignee_role !== null => __('service.tickets.assigned_role', ['role' => $this->roles->labels([$ticket->assignee_role])[$ticket->assignee_role]]),
                default => null,
            },
        ]);

        if ($given) {
            $this->notify->handle($ticket, 'assigned', $actor);
        }

        return $ticket;
    }
}
