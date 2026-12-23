<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Models\Department;

/**
 * Creates or updates a department of the current company.
 */
class SaveDepartment
{
    /**
     * @param  array{name: string, description?: string|null}  $data  validated
     */
    public function handle(?Department $department, array $data): Department
    {
        $department ??= new Department;
        $department->fill([
            'name' => trim($data['name']),
            'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
        ])->save();

        return $department;
    }
}
