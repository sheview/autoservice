<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Problem\Models\Problem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** The problem list: the user's scope + filters + sort. */
class SearchProblems
{
    public const SORTABLE = ['problem_no', 'priority', 'created_at', 'updated_at'];

    /** active = still running, known = the cause is known and there may be a workaround, all, or one status */
    public const STATUS_FILTERS = ['active', 'known', 'all', ...Problem::STATUSES];

    /** @return array{search: string, status: string, priority: string|null, owner: string|null, sort: string, direction: string} */
    public static function filtersFrom(Request $request): array
    {
        return [
            'search' => $request->string('search')->trim()->value(),
            'status' => in_array($request->input('status'), self::STATUS_FILTERS, true) ? $request->input('status') : 'active',
            'priority' => in_array($request->input('priority'), Problem::PRIORITIES, true) ? $request->input('priority') : null,
            'owner' => in_array($request->input('owner'), ['me', 'none'], true) ? $request->input('owner') : null,
            'sort' => in_array($request->input('sort'), self::SORTABLE, true) ? $request->input('sort') : 'created_at',
            'direction' => $request->input('direction') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /** @return Builder<Problem> */
    public function handle(User $user, array $filters): Builder
    {
        $search = $filters['search'];
        $status = $filters['status'];
        $direction = $filters['direction'];

        return self::visibleTo(Problem::query(), $user)
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($search) {
                foreach (['problem_no', 'title', 'root_cause', 'workaround'] as $column) {
                    $q->orWhere($column, 'like', "%{$search}%");
                }
            }))
            ->when($status === 'active', fn (Builder $q) => $q->whereIn('status', Problem::ACTIVE))
            ->when($status === 'known', fn (Builder $q) => $q->whereIn('status', Problem::FIXABLE))
            ->when(in_array($status, Problem::STATUSES, true), fn (Builder $q) => $q->where('status', $status))
            ->when($filters['priority'], fn (Builder $q, $priority) => $q->where('priority', $priority))
            ->when($filters['owner'] === 'me', fn (Builder $q) => $q->where('owner_id', $user->id))
            ->when($filters['owner'] === 'none', fn (Builder $q) => $q->whereNull('owner_id'))
            // "desc" priority = most urgent first
            ->when($filters['sort'] === 'priority',
                fn (Builder $q) => $q->orderByRaw("field(priority, 'critical', 'high', 'medium', 'low') ".($direction === 'desc' ? 'asc' : 'desc')),
                fn (Builder $q) => $q->orderBy($filters['sort'], $direction))
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<Problem>  $query
     * @return Builder<Problem>
     */
    public static function visibleTo(Builder $query, User $user): Builder
    {
        return DataScope::constrain($query, $user, 'problems.view', branch: null, customer: null,
            own: fn (Builder $q) => $q->where('created_by', $user->id)->orWhere('owner_id', $user->id));
    }
}
