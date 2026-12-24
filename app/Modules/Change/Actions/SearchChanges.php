<?php

namespace App\Modules\Change\Actions;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** The change list: the user's scope + filters + sort. */
class SearchChanges
{
    public const SORTABLE = ['change_no', 'planned_start_at', 'created_at'];

    public const STATUS_FILTERS = ['active', 'all', ...ChangeRequest::STATUSES];

    /** @return array{search: string, status: string, type: string|null, risk: string|null, sort: string, direction: string} */
    public static function filtersFrom(Request $request): array
    {
        return [
            'search' => $request->string('search')->trim()->value(),
            'status' => in_array($request->input('status'), self::STATUS_FILTERS, true) ? $request->input('status') : 'active',
            'type' => in_array($request->input('type'), ChangeRequest::TYPES, true) ? $request->input('type') : null,
            'risk' => in_array($request->input('risk'), ChangeRequest::RISKS, true) ? $request->input('risk') : null,
            'sort' => in_array($request->input('sort'), self::SORTABLE, true) ? $request->input('sort') : 'created_at',
            'direction' => $request->input('direction') === 'asc' ? 'asc' : 'desc',
        ];
    }

    /** @return Builder<ChangeRequest> */
    public function handle(User $user, array $filters): Builder
    {
        $search = $filters['search'];
        $status = $filters['status'];

        return self::visibleTo(ChangeRequest::query(), $user)
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('change_no', 'like', "%{$search}%")->orWhere('title', 'like', "%{$search}%")))
            ->when($status === 'active', fn (Builder $q) => $q->whereIn('status', ChangeRequest::ACTIVE))
            ->when(in_array($status, ChangeRequest::STATUSES, true), fn (Builder $q) => $q->where('status', $status))
            ->when($filters['type'], fn (Builder $q, $type) => $q->where('type', $type))
            ->when($filters['risk'], fn (Builder $q, $risk) => $q->where('risk', $risk))
            ->orderBy($filters['sort'], $filters['direction'])
            ->orderByDesc('id');
    }

    /**
     * @param  Builder<ChangeRequest>  $query
     * @return Builder<ChangeRequest>
     */
    public static function visibleTo(Builder $query, User $user, string $permission = 'changes.view'): Builder
    {
        return DataScope::constrain($query, $user, $permission, branch: null, customer: null,
            own: fn (Builder $q) => $q->where('created_by', $user->id)->orWhere('implementer_id', $user->id));
    }
}
