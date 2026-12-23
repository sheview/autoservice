<?php

namespace App\Modules\Maintenance\Actions;

use App\Modules\Maintenance\Models\PmVisit;
use Illuminate\Validation\ValidationException;

/**
 * Sets the appointment date and the technician (or department) of a round that is still to do. A change re-arms
 * the reminder e-mail (NotifyUpcomingPm).
 */
class UpdatePmVisit
{
    /**
     * @param  array{scheduled_on?: string|null, assignee_id?: int|null, assignee_department_id?: int|null}  $data  validated
     */
    public function handle(PmVisit $visit, array $data): PmVisit
    {
        if (! $visit->isOpen()) {
            throw ValidationException::withMessages(['visit' => __('maintenance.visits.not_open')]);
        }

        $assigneeId = $data['assignee_id'] ?? null;
        // Still with the one who took it (only the date changes): it stays their department's too.
        $sameAssignee = $assigneeId !== null && (int) $assigneeId === (int) $visit->assignee_id;

        $visit->fill([
            'scheduled_on' => $data['scheduled_on'] ?? null,
            'assignee_id' => $assigneeId,
            // A person, or else a department.
            'assignee_department_id' => match (true) {
                $sameAssignee => $visit->assignee_department_id,
                $assigneeId !== null => null,
                default => $data['assignee_department_id'] ?? null,
            },
        ]);
        // A new date or technician gets its own reminder.
        if ($visit->isDirty(['scheduled_on', 'assignee_id', 'assignee_department_id'])) {
            $visit->reminded_at = null;
        }
        $visit->save();

        return $visit;
    }
}
