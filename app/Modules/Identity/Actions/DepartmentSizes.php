<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\User;

/**
 * How many active staff are in each department of the current tenant (departments with none are left out).
 */
class DepartmentSizes
{
    /**
     * @return array<int, int> department id => people
     */
    public function handle(): array
    {
        return User::query()->where('is_active', true)->whereNotNull('department_id')
            ->groupBy('department_id')->selectRaw('department_id, count(*) as total')
            ->toBase()->pluck('total', 'department_id')
            ->map(fn ($total) => (int) $total)->all();
    }
}
