<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Tenancy\Models\Department;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The departments of the current tenant a job can be given to, for other modules, with how many active
 * staff in each hold a permission. One with nobody who does is listed (people 0) but may not be chosen:
 * no one would see the job.
 */
class DepartmentsWithPermission
{
    public function __construct(private UsersWithPermission $usersWithPermission) {}

    /**
     * @return list<array{id: int, name: string, people: int}>
     */
    public function handle(string $permission): array
    {
        $people = $this->usersWithPermission->handle($permission)->whereNotNull('department_id')->countBy('department_id');

        return Department::query()->orderBy('name')->get(['id', 'name'])
            ->map(fn (Department $department) => [
                'id' => $department->id,
                'name' => $department->name,
                'people' => (int) ($people[$department->id] ?? 0),
            ])->all();
    }

    /**
     * The staff of a department who hold the permission.
     *
     * @return list<int> user ids
     */
    public function people(int $departmentId, string $permission): array
    {
        return $this->usersWithPermission->handle($permission)->where('department_id', $departmentId)->modelKeys();
    }

    /**
     * Names by id, deleted departments too.
     *
     * @param  list<int|null>  $ids
     * @return array<int, string>
     */
    public function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : Department::withTrashed()->whereKey($ids)->pluck('name', 'id')->all();
    }

    /** Validation: a department of this tenant with someone who holds the permission. */
    public function rule(string $permission): ValidationRule
    {
        return new class($this, $permission) implements ValidationRule
        {
            public function __construct(private DepartmentsWithPermission $departments, private string $permission) {}

            public function validate(string $attribute, mixed $value, Closure $fail): void
            {
                $department = collect($this->departments->handle($this->permission))->firstWhere('id', (int) $value);
                if ($department === null) {
                    $fail('validation.exists')->translate();
                } elseif ($department['people'] === 0) {
                    $fail('tenancy.departments.nobody')->translate();
                }
            }
        };
    }
}
