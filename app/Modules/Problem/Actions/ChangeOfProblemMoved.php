<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use Illuminate\Support\Facades\DB;

/**
 * Follows the change made to fix a problem for good: opened → the problem waits for the fix; closed
 * with success → the problem is watched for MONITOR_DAYS; anything else is only noted, and the
 * problem keeps waiting.
 */
class ChangeOfProblemMoved
{
    public const MONITOR_DAYS = 30;

    /** @param  'opened'|'success'|'failed'|'rolled_back'|'cancelled'  $outcome */
    public function handle(User $actor, int $problemId, string $changeNo, string $outcome, ?string $note = null): void
    {
        DB::transaction(function () use ($actor, $problemId, $changeNo, $outcome, $note) {
            $problem = Problem::query()->lockForUpdate()->find($problemId);
            if ($problem === null) {
                return;
            }

            $from = $problem->status;
            if ($outcome === 'opened' && $from === Problem::STATUS_KNOWN_ERROR) {
                $problem->status = Problem::STATUS_PENDING_FIX;
            } elseif ($outcome === 'success' && in_array($from, Problem::FIXABLE, true)) {
                $problem->fill([
                    'status' => Problem::STATUS_MONITORING,
                    'resolution' => trim("{$changeNo}: {$note}", ': '),
                    'monitor_until' => today()->addDays(self::MONITOR_DAYS),
                ]);
            }
            $problem->save();

            $problem->events()->create([
                'type' => "change_{$outcome}", 'user_id' => $actor->id, 'user_name' => $actor->name,
                'from_status' => $from, 'to_status' => $problem->status,
                'body' => $changeNo.($note ? ": {$note}" : ''),
            ]);
        });
    }
}
