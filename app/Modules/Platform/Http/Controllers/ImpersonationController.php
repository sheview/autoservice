<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Actions\DeleteTenant;
use App\Modules\Platform\Actions\StartImpersonation;
use App\Modules\Platform\Actions\StopImpersonation;
use App\Modules\Platform\Actions\TicketCompanies;
use App\Modules\Platform\Support\Impersonation;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\Subscription;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ImpersonationController extends Controller
{
    public const TABS = ['active', 'expired', 'deleted'];

    /** Columns the list sorts by (the name breaks ties). */
    public const SORTABLE = ['name', 'company_code', 'subscription_ends_on'];

    public function index(Request $request, Impersonation $impersonation): Response
    {
        abort_unless($impersonation->active() || $impersonation->mayImpersonate($request->user()), 403);

        $search = $request->string('search')->trim()->value();
        $sort = in_array($request->input('sort'), self::SORTABLE, true) ? $request->input('sort') : 'name';
        $direction = $request->input('direction') === 'desc' ? 'desc' : 'asc';
        // In use / paid period ended (may be deleted) / deleted (may be brought back; who manages companies only).
        $tabs = $request->user()->checkPermissionTo(TenantModuleController::PERMISSION) && ! $impersonation->active()
            ? self::TABS : ['active', 'expired'];
        $tab = in_array($request->input('tab'), $tabs, true) ? $request->input('tab') : 'active';
        $today = today()->toDateString();
        $inTab = fn (string $tab) => Tenant::query()
            ->where('is_platform', false)
            ->when($tab === 'deleted', fn ($q) => $q->onlyTrashed())
            ->when($tab === 'expired', fn ($q) => $q->whereNotNull('subscription_ends_on')->where('subscription_ends_on', '<', $today))
            ->when($tab === 'active', fn ($q) => $q->where(fn ($q) => $q->whereNull('subscription_ends_on')->orWhere('subscription_ends_on', '>=', $today)));

        $tenants = $inTab($tab)
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('subdomain', 'like', "%{$search}%")))
            ->orderBy($sort, $direction)
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Tenant $tenant) => [
                ...$tenant->only(['id', 'ulid', 'name', 'subdomain', 'company_code', 'status']),
                'subscription' => Subscription::of($tenant),
                'deletable' => $tab === 'expired' && in_array(Subscription::of($tenant)['state'], DeleteTenant::EXPIRED_STATES, true),
                'deleted_at' => $tenant->deleted_at?->timezone(config('app.timezone'))->toDateString(),
            ]);

        return Inertia::render('Platform/Impersonation/Index', [
            'tenants' => $tenants,
            'filters' => ['search' => $search, 'tab' => $tab, 'sort' => $sort, 'direction' => $direction],
            'tabs' => collect($tabs)->mapWithKeys(fn (string $key) => [$key => $inTab($key)->count()]),
        ]);
    }

    public function store(Request $request, Tenant $tenant, StartImpersonation $start, TicketCompanies $ticketCompanies): RedirectResponse
    {
        // Asked before moving: the choice of company on the ticket form goes on to that form there.
        $toTicket = $request->input('then') === 'ticket' && $ticketCompanies->canOpen($request->user(), $tenant);
        $start->handle($request->user(), $tenant, $request->session());

        if ($toTicket) {
            return redirect()->route('service.tickets.create')->with('ticket_company', $tenant->ulid);
        }

        return redirect()->route('dashboard');
    }

    public function destroy(Request $request, StopImpersonation $stop): RedirectResponse
    {
        $stop->handle($request->user(), $request->session());

        return redirect()->route('platform.impersonation.index');
    }
}
