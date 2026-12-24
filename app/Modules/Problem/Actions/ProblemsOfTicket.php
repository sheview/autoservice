<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;
use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Actions\RepeatTickets;
use Illuminate\Database\Eloquent\Builder;

/**
 * For the ticket page (staff): the problems the ticket belongs to with their workaround, those of
 * earlier tickets of the same device, and whether the device keeps breaking down with no problem
 * opened for it.
 */
class ProblemsOfTicket
{
    /** This many tickets of one device within RepeatTickets::DAYS is worth a problem. */
    public const REPEATS = 3;

    public function __construct(private Modules $modules, private RepeatTickets $repeats) {}

    /**
     * @return array{linked: list<array<string, mixed>>, related: list<array<string, mixed>>, repeats: int, days: int, suggest: bool, can_create: bool}|null
     */
    public function handle(User $user, int $ticketId): ?array
    {
        if ($user->customer_id !== null || ! $this->modules->enabled('problem') || ! $user->can('viewAny', Problem::class)) {
            return null;
        }

        $same = $this->repeats->handle($ticketId);
        $of = fn (array $tickets) => SearchProblems::visibleTo(Problem::query(), $user)
            ->where('status', '!=', Problem::STATUS_CANCELLED)
            ->whereHas('ticketLinks', fn (Builder $q) => $q->whereIn('ticket_id', $tickets))
            ->orderByDesc('id')->get();

        $linked = $of([$ticketId]);
        $related = $same === [] ? collect() : $of($same)->whereNotIn('id', $linked->modelKeys())->filter->isActive();
        $row = fn (Problem $problem) => [
            ...$problem->only(['ulid', 'problem_no', 'title', 'status', 'root_cause', 'workaround']),
            'can_link' => $problem->isActive() && $user->can('update', $problem),
        ];
        $repeats = count($same) + 1;

        return [
            'linked' => $linked->map($row)->values()->all(),
            'related' => $related->map($row)->values()->all(),
            'repeats' => $repeats,
            'days' => RepeatTickets::DAYS,
            'suggest' => $repeats >= self::REPEATS && $linked->isEmpty() && $related->isEmpty(),
            'can_create' => $user->can('create', Problem::class),
        ];
    }
}
