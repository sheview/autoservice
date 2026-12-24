<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Actions\TicketFacts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The problem form filled in from its tickets, counted here and sent nowhere: what keeps happening
 * and how often, the cause technicians noted most, the last fix that worked. A person checks it.
 */
class SummariseTickets
{
    public function __construct(private TicketFacts $facts, private UsersWithPermission $usersWithPermission) {}

    /**
     * @param  list<string>  $ulids
     * @return array{title: string, description: string, priority: string, owner_id: int|null, root_cause: string, workaround: string}|null
     */
    public function handle(User $user, array $ulids): ?array
    {
        $tickets = collect($this->facts->handle($user, $ulids));
        if ($tickets->isEmpty()) {
            return null;
        }

        $count = $tickets->count();
        $titles = $this->byCount($tickets->pluck('title'));
        $causes = $this->byCount($tickets->pluck('cause'));
        $parts = $this->byCount($tickets->pluck('parts')->flatten());
        $devices = $tickets->pluck('device')->filter()->unique();
        $first = Carbon::parse($tickets->first()['opened_at']);
        $last = Carbon::parse($tickets->last()['opened_at']);
        $list = fn (Collection $counts) => $counts->take(5)
            ->map(fn (int $times, string $text) => $times > 1 ? __('problem.summary.times', ['text' => $text, 'count' => $times]) : $text)->implode(', ');

        $lines = [
            $devices->isNotEmpty() ? __('problem.summary.device', ['device' => $devices->take(3)->implode(', ')]) : null,
            $count > 1
                ? __('problem.summary.period', ['count' => $count, 'from' => $first->format('d/m/Y'), 'to' => $last->format('d/m/Y')])
                : __('problem.summary.once', ['date' => $first->format('d/m/Y')]),
            // How often, once there is an interval worth telling.
            $count > 1 && $first->diffInDays($last) >= $count - 1
                ? __('problem.summary.every', ['days' => max(1, (int) round($first->diffInDays($last) / ($count - 1)))]) : null,
            __('problem.summary.symptoms', ['list' => $list($titles)]),
            $causes->isNotEmpty() ? __('problem.summary.causes', ['list' => $list($causes)]) : __('problem.summary.no_causes'),
            $parts->isNotEmpty() ? __('problem.summary.parts', ['list' => $list($parts)]) : null,
            $count === 1 ? $tickets->first()['description'] : null,
        ];

        $urgency = array_flip(array_reverse(Problem::PRIORITIES)); // low 0 ... critical 3
        $priority = $tickets->pluck('priority')->sortByDesc(fn (string $value) => $urgency[$value] ?? 0)->first();
        if ($count >= ProblemsOfTicket::REPEATS && ($urgency[$priority] ?? 0) < $urgency['high']) {
            $priority = 'high';
        }

        // Whoever worked on it last knows it best, when they may look into problems; else who opens it.
        $owners = $this->usersWithPermission->handle('problems.update')->modelKeys();
        $owner = $tickets->pluck('assignee_id')->push($user->id)
            ->filter(fn (?int $id) => $id !== null && in_array($id, $owners, true));

        return [
            'title' => Str::limit($count > 1 ? __('problem.summary.title', ['title' => $titles->keys()->first(), 'count' => $count]) : $titles->keys()->first(), 255, ''),
            'description' => implode("\n", array_filter($lines, filled(...))),
            'priority' => $priority,
            'owner_id' => $owner->count() > 1 ? $owner->slice(0, -1)->last() : $owner->first(),
            'root_cause' => (string) $causes->keys()->first(),
            'workaround' => (string) $tickets->pluck('fixes')->flatten()->last(),
        ];
    }

    /**
     * The texts with how many times each was written, most first; the later one first when even.
     *
     * @param  Collection<int, string|null>  $texts
     * @return Collection<string, int>
     */
    private function byCount(Collection $texts): Collection
    {
        return $texts->map(fn (?string $text) => trim((string) $text))->filter()->reverse()
            ->groupBy(fn (string $text) => mb_strtolower($text))
            ->sortByDesc(fn (Collection $same) => $same->count())
            ->mapWithKeys(fn (Collection $same) => [(string) $same->first() => $same->count()]);
    }
}
