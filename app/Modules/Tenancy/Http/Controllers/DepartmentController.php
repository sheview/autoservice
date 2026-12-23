<?php

namespace App\Modules\Tenancy\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\DepartmentSizes;
use App\Modules\Tenancy\Actions\DeleteDepartment;
use App\Modules\Tenancy\Actions\SaveDepartment;
use App\Modules\Tenancy\Http\Requests\DepartmentRequest;
use App\Modules\Tenancy\Models\Department;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The company's departments, set up by its admin (company.manage). Users are put in one on the user form.
 */
class DepartmentController extends Controller
{
    public const PERMISSION = 'company.manage';

    private const SORTABLE = ['name', 'created_at'];

    public function index(Request $request, DepartmentSizes $sizes): Response
    {
        Gate::authorize(self::PERMISSION);

        $filters = [
            'search' => $request->string('search')->trim()->value(),
            // Departments with people in them, or still without.
            'people' => in_array($request->input('people'), ['yes', 'no'], true) ? $request->input('people') : null,
            'sort' => in_array($request->input('sort'), self::SORTABLE, true) ? $request->input('sort') : 'name',
            'direction' => $request->input('direction') === 'desc' ? 'desc' : 'asc',
        ];
        $people = $sizes->handle();

        return Inertia::render('Tenancy/Departments', [
            'departments' => Department::query()
                ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($q) => $q
                    ->where('name', 'like', "%{$filters['search']}%")
                    ->orWhere('description', 'like', "%{$filters['search']}%")))
                ->when($filters['people'] === 'yes', fn ($q) => $q->whereKey(array_keys($people)))
                ->when($filters['people'] === 'no', fn ($q) => $q->whereKeyNot(array_keys($people)))
                ->orderBy($filters['sort'], $filters['direction'])
                ->orderBy('id')
                ->paginate(20)
                ->withQueryString()
                ->through(fn (Department $department) => [
                    ...$department->only(['id', 'name', 'description']),
                    'people' => $people[$department->id] ?? 0,
                ]),
            'filters' => $filters,
        ]);
    }

    public function store(DepartmentRequest $request, SaveDepartment $save): RedirectResponse
    {
        $save->handle(null, $request->validated());

        return back()->with('success', __('tenancy.departments.created'));
    }

    public function update(DepartmentRequest $request, Department $department, SaveDepartment $save): RedirectResponse
    {
        $save->handle($department, $request->validated());

        return back()->with('success', __('tenancy.departments.updated'));
    }

    public function destroy(Department $department, DeleteDepartment $delete): RedirectResponse
    {
        Gate::authorize(self::PERMISSION);

        $delete->handle($department);

        return back()->with('success', __('tenancy.departments.deleted'));
    }
}
