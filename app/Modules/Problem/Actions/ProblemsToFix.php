<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Problem\Models\Problem;

/** The problems whose cause is known and that wait for a permanent fix, for the change module: only those the user may act on. */
class ProblemsToFix
{
    public function __construct(private Modules $modules) {}

    /** @return list<array{id: int, ulid: string, problem_no: string, title: string, priority: string, status: string, root_cause: string|null, owner_id: int|null}> */
    public function handle(User $user): array
    {
        if (! $this->modules->enabled('problem') || $user->customer_id !== null) {
            return [];
        }

        return SearchProblems::visibleTo(Problem::query(), $user)
            ->whereIn('status', Problem::FIXABLE)
            ->orderByRaw("field(priority, 'critical', 'high', 'medium', 'low')")->orderBy('id')->get()
            ->filter(fn (Problem $problem) => $user->can('update', $problem))
            ->map(fn (Problem $problem) => $problem->only(['id', 'ulid', 'problem_no', 'title', 'priority', 'status', 'root_cause', 'owner_id']))
            ->values()->all();
    }
}
