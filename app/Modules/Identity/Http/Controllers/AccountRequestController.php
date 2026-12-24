<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\AccountStanding;
use App\Modules\Identity\Actions\ApproveAccountRequest;
use App\Modules\Identity\Actions\RejectAccountRequest;
use App\Modules\Identity\Actions\SetSignup;
use App\Modules\Identity\Http\Requests\ApproveAccountForm;
use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Identity\Support\GrantableRoles;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Identity\Support\Signup;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Tenancy\Models\Branch;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\CompanyProfile;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The people who asked for an account through the company's sign-up page: who may add users
 * approves them or turns them down; who may change the company switches the page on or off.
 */
class AccountRequestController extends Controller
{
    private const SORTABLE = ['name', 'email', 'status', 'created_at'];

    public function __construct(private TenantContext $context, private AccountStanding $standing) {}

    public function index(Request $request): Response
    {
        Gate::authorize('create', User::class);
        $tenant = $this->company();
        $user = $request->user();

        $filters = [
            'search' => $request->string('search')->trim()->value(),
            'status' => in_array($request->input('status'), AccountRequest::STATUSES, true) ? $request->input('status') : null,
            'sort' => in_array($request->input('sort'), self::SORTABLE, true) ? $request->input('sort') : 'created_at',
            'direction' => $request->input('direction') === 'asc' ? 'asc' : 'desc',
        ];

        $requests = AccountRequest::query()
            ->when($filters['search'] !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$filters['search']}%")
                ->orWhere('email', 'like', "%{$filters['search']}%")
                ->orWhere('phone', 'like', "%{$filters['search']}%")))
            ->when($filters['status'], fn ($q, $status) => $q->where('status', $status))
            ->orderBy($filters['sort'], $filters['direction'])
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (AccountRequest $row) => [
                ...$row->only(['ulid', 'name', 'email', 'phone', 'position', 'status', 'reject_reason', 'reviewed_by_name']),
                'created_at' => $row->created_at?->toIso8601String(),
                'reviewed_at' => $row->reviewed_at?->toIso8601String(),
                // How the e-mail stands now: an account may have been made since they asked.
                'account' => $row->status === AccountRequest::STATUS_PENDING ? $this->standing->ofAccount($row->email)['state'] : null,
                'company_email' => Str::replaceLast('@', '+'.$tenant->company_code.'@', $row->email),
            ]);

        $ownBranchOnly = DataScope::of($user, 'users.manage') === PermissionCatalog::SCOPE_BRANCH;

        return Inertia::render('Identity/AccountRequests/Index', [
            'requests' => $requests,
            'filters' => $filters,
            'roles' => GrantableRoles::for($user)->where('name', '!=', PermissionCatalog::CUSTOMER_ROLE)
                ->map(fn (Role $role) => $role->only(['name', 'label']))->values()->all(),
            'branches' => Branch::orderBy('name')
                ->when($ownBranchOnly, fn ($q) => $q->whereKey($user->branch_id))
                ->get(['id', 'name'])->toArray(),
            'signup' => [
                'possible' => Signup::possible($tenant),
                'enabled' => Signup::enabled($tenant),
                'url' => PublicUrl::forTenant($tenant, '/signup'),
            ],
            'can' => ['configure' => $user->can(CompanyProfile::PERMISSION)],
        ]);
    }

    public function approve(ApproveAccountForm $form, AccountRequest $accountRequest, ApproveAccountRequest $approve): RedirectResponse
    {
        $approve->handle($accountRequest, $form->validated(), $form->user());

        return back()->with('success', __('identity.account_requests.approved', ['name' => $accountRequest->name]));
    }

    public function reject(Request $request, AccountRequest $accountRequest, RejectAccountRequest $reject): RedirectResponse
    {
        Gate::authorize('create', User::class);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']], attributes: __('identity.account_requests.fields'));
        $reject->handle($accountRequest, $data['reason'], $request->user());

        return back()->with('success', __('identity.account_requests.rejected', ['name' => $accountRequest->name]));
    }

    public function settings(Request $request, SetSignup $setSignup): RedirectResponse
    {
        Gate::authorize(CompanyProfile::PERMISSION);
        $tenant = $this->company();
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        abort_if($enabled && ! Signup::possible($tenant), 422);
        $setSignup->handle($tenant, $enabled);

        return back()->with('success', __($enabled ? 'identity.account_requests.switched_on' : 'identity.account_requests.switched_off'));
    }

    private function company(): Tenant
    {
        $tenant = $this->context->tenant();
        abort_if($tenant === null || $tenant->is_platform, 404);

        return $tenant;
    }
}
