<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;

/** A problem as a plain array, for the change module; null when the user may not see it. */
class ProblemBrief
{
    /** @return array{id: int, ulid: string, problem_no: string, title: string, status: string, root_cause: string|null, fixable: bool}|null */
    public function handle(User $user, int|string $idOrUlid): ?array
    {
        $problem = Problem::query()->where(is_int($idOrUlid) ? 'id' : 'ulid', $idOrUlid)->first();
        if ($problem === null || ! $user->can('view', $problem)) {
            return null;
        }

        return [
            ...$problem->only(['id', 'ulid', 'problem_no', 'title', 'status', 'root_cause']),
            'fixable' => in_array($problem->status, Problem::FIXABLE, true) && $user->can('update', $problem),
        ];
    }
}
