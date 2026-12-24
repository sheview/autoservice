<?php

namespace App\Modules\Change\Actions;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;

/** The changes made to fix a problem for good, for the Problem module. */
class ChangesOfProblem
{
    public function __construct(private Modules $modules) {}

    /** @return list<array{ulid: string, change_no: string, title: string, status: string, result: string|null}> */
    public function handle(User $user, int $problemId): array
    {
        if (! $this->modules->enabled('change')) {
            return [];
        }

        return SearchChanges::visibleTo(ChangeRequest::query(), $user)->where('problem_id', $problemId)->orderByDesc('id')->get()
            ->map(fn (ChangeRequest $change) => $change->only(['ulid', 'change_no', 'title', 'status', 'result']))->all();
    }

    public function running(int $problemId): bool
    {
        return ChangeRequest::query()->where('problem_id', $problemId)->whereIn('status', ChangeRequest::ACTIVE)->exists();
    }

    public function canCreate(User $user): bool
    {
        return $this->modules->enabled('change') && $user->can('create', ChangeRequest::class);
    }
}
