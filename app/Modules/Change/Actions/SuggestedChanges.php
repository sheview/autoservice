<?php

namespace App\Modules\Change\Actions;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Problem\Actions\ProblemsToFix;

/** The problems that should have a change to fix them for good and have none running, for the change list. */
class SuggestedChanges
{
    public function __construct(private ProblemsToFix $problems) {}

    /** @return list<array<string, mixed>> */
    public function handle(User $user): array
    {
        if (! $user->can('create', ChangeRequest::class)) {
            return [];
        }

        $problems = $this->problems->handle($user);
        $running = ChangeRequest::query()->whereIn('problem_id', array_column($problems, 'id'))
            ->whereIn('status', ChangeRequest::ACTIVE)->pluck('problem_id')->all();

        return array_values(array_filter($problems, fn (array $problem) => ! in_array($problem['id'], $running, true)));
    }
}
