<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Problem\Models\Problem;
use App\Modules\Problem\Models\ProblemTicket;
use App\Modules\Service\Actions\TicketsWorthAProblem;
use Illuminate\Database\Eloquent\Builder;

/**
 * What should have a problem and has none yet, for the problem list: devices that keep breaking
 * down and critical tickets. Nothing for who may not open one.
 */
class SuggestedProblems
{
    public function __construct(private Modules $modules, private TicketsWorthAProblem $tickets) {}

    /** @return list<array<string, mixed>> */
    public function handle(User $user): array
    {
        if (! $this->modules->enabled('service') || ! $user->can('create', Problem::class)) {
            return [];
        }

        $of = fn (array $statuses) => ProblemTicket::query()
            ->whereHas('problem', fn (Builder $q) => $q->whereIn('status', $statuses))
            ->pluck('ticket_id')->map(fn ($id) => (int) $id)->all();

        return $this->tickets->handle($user, ProblemsOfTicket::REPEATS, $of([...Problem::ACTIVE, Problem::STATUS_CLOSED]), $of(Problem::ACTIVE));
    }
}
