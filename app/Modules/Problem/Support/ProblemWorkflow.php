<?php

namespace App\Modules\Problem\Support;

use App\Modules\Problem\Models\Problem;

/**
 * open → investigating → known_error → pending_fix → monitoring → closed. A small problem may skip
 * steps forward; one that comes back goes to investigating again.
 */
class ProblemWorkflow
{
    /** @var array<string, array{from: list<string>, to: string}> */
    public const ACTIONS = [
        'investigate' => ['from' => [Problem::STATUS_OPEN], 'to' => Problem::STATUS_INVESTIGATING],
        // Needs the root cause.
        'known_error' => ['from' => [Problem::STATUS_OPEN, Problem::STATUS_INVESTIGATING], 'to' => Problem::STATUS_KNOWN_ERROR],
        'plan_fix' => ['from' => [Problem::STATUS_KNOWN_ERROR], 'to' => Problem::STATUS_PENDING_FIX],
        // Needs what was done for good, and until when to watch.
        'monitor' => ['from' => [Problem::STATUS_KNOWN_ERROR, Problem::STATUS_PENDING_FIX], 'to' => Problem::STATUS_MONITORING],
        // Needs someone to confirm that it did not come back.
        'close' => ['from' => [Problem::STATUS_MONITORING], 'to' => Problem::STATUS_CLOSED],
        'recur' => ['from' => [Problem::STATUS_MONITORING, Problem::STATUS_CLOSED], 'to' => Problem::STATUS_INVESTIGATING],
        'cancel' => ['from' => [Problem::STATUS_OPEN, Problem::STATUS_INVESTIGATING, Problem::STATUS_KNOWN_ERROR, Problem::STATUS_PENDING_FIX], 'to' => Problem::STATUS_CANCELLED],
    ];

    public static function allows(Problem $problem, string $action): bool
    {
        return in_array($problem->status, self::ACTIONS[$action]['from'] ?? [], true);
    }

    /** @return list<string> */
    public static function actionsOf(Problem $problem): array
    {
        return array_values(array_filter(array_keys(self::ACTIONS), fn (string $action) => self::allows($problem, $action)));
    }
}
