<?php

namespace App\Modules\Tenancy\Actions;

use App\Modules\Tenancy\Models\Department;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Soft-deletes a department that nobody is in and no unfinished job is waiting in. Finished jobs
 * keep pointing at it.
 */
class DeleteDepartment
{
    public function handle(Department $department): void
    {
        // Tables of other modules, read by table and not by their models.
        $rows = fn (string $table, string $column) => DB::table($table)
            ->where('tenant_id', $department->tenant_id)
            ->where($column, $department->id)
            ->whereNull('deleted_at');

        if ($rows('users', 'department_id')->exists()) {
            throw ValidationException::withMessages(['department' => __('tenancy.departments.has_users')]);
        }
        if ($rows('tickets', 'assignee_department_id')->whereNull('closed_at')->whereNull('cancelled_at')->exists()
            || $rows('pm_visits', 'assignee_department_id')->whereNull('completed_at')->whereNull('cancelled_at')->exists()) {
            throw ValidationException::withMessages(['department' => __('tenancy.departments.has_jobs')]);
        }

        $department->delete();
    }
}
