<?php

namespace App\Modules\Change\Actions;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Change\Support\ChangeWorkflow;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Actions\SendAlert;
use App\Modules\Problem\Actions\ChangeOfProblemMoved;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a change along ChangeWorkflow; the problem it fixes follows (ChangeOfProblemMoved).
 */
class MoveChange
{
    public function __construct(private ChangeOfProblemMoved $problemMoved, private SendAlert $sendAlert) {}

    /** @param  array{note?: string|null, result?: string}  $data */
    public function handle(User $actor, ChangeRequest $change, string $action, array $data = []): ChangeRequest
    {
        return DB::transaction(function () use ($actor, $change, $action, $data) {
            $change = ChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
            if (! ChangeWorkflow::allows($change, $action)) {
                throw ValidationException::withMessages(['action' => __('change.not_allowed')]);
            }
            if (ChangeWorkflow::isOwnDecision($change, $actor, $action)) {
                throw ValidationException::withMessages(['action' => __('change.not_own')]);
            }

            $from = $change->status;
            $note = $data['note'] ?? null;
            $change->fill(match ($action) {
                'approve' => ['approved_by_name' => $actor->name, 'approved_at' => now()],
                'start' => ['started_at' => now()],
                'finish' => ['finished_at' => now(), 'result' => $data['result'], 'result_note' => $note],
                'close' => ['closed_at' => now()],
                default => [],
            });
            $change->status = ChangeWorkflow::ACTIONS[$action]['to'];
            $change->save();

            $change->events()->create([
                'type' => $action === 'reject' ? 'rejected' : 'status', 'user_id' => $actor->id, 'user_name' => $actor->name,
                'from_status' => $from, 'to_status' => $change->status, 'body' => $note,
            ]);

            if ($change->problem_id !== null && in_array($action, ['close', 'cancel'], true)) {
                $this->problemMoved->handle($actor, $change->problem_id, $change->change_no,
                    $action === 'cancel' ? 'cancelled' : $change->result, $action === 'cancel' ? $note : $change->result_note);
            }

            $event = ['submit' => 'change_requested', 'approve' => 'change_approved', 'reject' => 'change_rejected'][$action] ?? null;
            if ($event !== null) {
                $this->sendAlert->handle($event, [
                    'no' => $change->change_no, 'title' => $change->title, 'actor' => $actor->name, 'note' => $note,
                    'type' => __("ui.changes.types.{$change->type}"), 'risk' => __("ui.changes.risks.{$change->risk}"),
                    'when' => $change->planned_start_at->format('d/m/Y H:i'),
                ], route('change.changes.show', $change));
            }

            return $change;
        });
    }
}
