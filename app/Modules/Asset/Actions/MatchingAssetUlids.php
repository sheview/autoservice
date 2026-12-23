<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Identity\Models\User;

/**
 * The ulids of every asset, not just one page, that PaginateAssets would list among the given ids.
 */
class MatchingAssetUlids
{
    public function __construct(private SearchAssets $search) {}

    /**
     * @param  array<string, mixed>  $filters  from SearchAssets::filtersFrom()
     * @param  list<int>  $ids
     * @return list<string>
     */
    public function handle(User $user, array $filters, array $ids): array
    {
        return $this->search->handle($user, $filters)->whereKey($ids)->pluck('ulid')->all();
    }
}
