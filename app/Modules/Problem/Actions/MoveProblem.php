<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Change\Actions\ChangesOfProblem;
use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use App\Modules\Problem\Support\ProblemWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moves a problem along ProblemWorkflow. Not closed, and not cancelled, while a change made for it
 * is still running.
 */
class MoveProblem
{
    public function __construct(private ChangesOfProblem $changes) {}

    /**
     * @param  array{note?: string|null, root_cause?: string, workaround?: string|null, resolution?: string, monitor_until?: string}  $data
     */
    public function handle(User $actor, Problem $problem, string $action, array $data = []): Problem
    {
        return DB::transaction(function () use ($actor, $problem, $action, $data) {
            $problem = Problem::query()->lockForUpdate()->findOrFail($problem->id);
            if (! ProblemWorkflow::allows($problem, $action)) {
                throw ValidationException::withMessages(['action' => __('problem.not_allowed')]);
            }
            if (in_array($action, ['close', 'cancel'], true) && $this->changes->running($problem->id)) {
                throw ValidationException::withMessages(['action' => __('problem.change_running')]);
            }

            $from = $problem->status;
            $problem->fill(match ($action) {
                'known_error' => [
                    'root_cause' => $data['root_cause'], 'workaround' => $data['workaround'] ?? $problem->workaround,
                    'known_error_at' => $problem->known_error_at ?? now(),
                ],
                'monitor' => ['resolution' => $data['resolution'], 'monitor_until' => $data['monitor_until']],
                'close' => ['closed_at' => now()],
                'recur' => ['closed_at' => null, 'monitor_until' => null],
                default => [],
            });
            $problem->status = ProblemWorkflow::ACTIONS[$action]['to'];
            $problem->save();

            $problem->events()->create([
                'type' => $action === 'recur' ? 'recurred' : 'status', 'user_id' => $actor->id, 'user_name' => $actor->name,
                'from_status' => $from, 'to_status' => $problem->status,
                'body' => $data['note'] ?? $data['root_cause'] ?? $data['resolution'] ?? null,
            ]);

            return $problem;
        });
    }
}
