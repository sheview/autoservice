<?php

namespace App\Modules\Contract\Actions;

use App\Modules\Contract\Models\Contract;

/**
 * Of these contracts, those that do not pay for parts (the customer is charged for them), for
 * other modules. Deleted contracts count too: a job keeps the terms it was opened under.
 */
class ContractsWithoutParts
{
    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function handle(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : Contract::withTrashed()->whereKey($ids)->where('parts_included', false)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
