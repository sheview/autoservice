<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\AssetTrend;
use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Contract\Actions\SearchContracts;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Inventory\Actions\PartTrend;
use App\Modules\Inventory\Actions\PartUsageReport;
use App\Modules\Maintenance\Actions\PmDashboard;
use App\Modules\Platform\Actions\PlatformDashboard;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\TicketDashboard;
use App\Modules\Service\Actions\TicketInsights;
use App\Modules\Service\Actions\TicketTrend;
use App\Modules\Survey\Actions\SurveyReport;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The home page (dashboard.view): what needs attention now, one card per module the user may see,
 * and charts of repairs and assets over a calendar year (?year=, this year by default). A card is
 * null when its module is off or the user lacks its permission; each card counts only what the
 * user may see (the scoped searches of its module, e.g. a technician's own work). The platform
 * tenant has no company data, so its users get the shortcuts only. Without dashboard.view the
 * user is sent to the first page of their menu. The ticket figures and breakdowns (insights) can
 * be narrowed to the user's own work (?scope=mine) and, for staff who see customers, to one
 * customer (?customer_id=); the yearly charts are not narrowed.
 */
class DashboardController extends Controller
{
    /** The earliest year the charts may be asked for. */
    public const FIRST_YEAR = 2000;

    public const PERMISSION = 'dashboard.view';

    public function __invoke(
        Request $request,
        Modules $modules,
        TicketDashboard $tickets,
        PmDashboard $pm,
        SearchContracts $contracts,
        PartUsageReport $parts,
        SurveyReport $surveys,
        TicketTrend $ticketTrend,
        AssetTrend $assetTrend,
        PartTrend $partTrend,
        TenantContext $context,
        PlatformDashboard $platformDashboard,
        TicketInsights $insights,
        ListCustomers $listCustomers,
    ): Response|RedirectResponse {
        $user = $request->user();
        // The platform's own workspace: the customer companies instead of company work.
        $platformHome = ($context->tenant()?->is_platform ?? false) && $user->can('platform.impersonate');

        if (! $platformHome && ! $user->can(self::PERMISSION)) {
            $first = $modules->navigation($user->getAllPermissions()->pluck('name'), $user->customer_id !== null, $user)[0]['href'] ?? null;
            abort_if($first === null, 403);

            return redirect($first);
        }

        $on = fn (string $module, string $permission) => $modules->enabled($module) && $user->can($permission);
        $staff = $user->customer_id === null;
        // Survey figures are for the whole company, or one customer: not for a scope "own".
        $surveyScope = DataScope::of($user, 'surveys.view');

        // The charts show one calendar year: this year unless an earlier one is picked.
        $thisYear = now()->year;
        $year = $request->integer('year', $thisYear);
        $year = $year >= self::FIRST_YEAR && $year <= $thisYear ? $year : $thisYear;

        $ticketsOn = $on('service', 'tickets.view');
        // The customers to narrow the ticket figures to: staff who see customers.
        $customers = $ticketsOn && $staff && $modules->enabled('contract') && $user->can('customers.view')
            ? $listCustomers->handle(user: $user) : null;
        $customerId = $request->integer('customer_id');
        $filters = [
            'scope' => $ticketsOn && $staff && $request->input('scope') === 'mine' ? 'mine' : 'all',
            'customer_id' => $customers !== null && in_array($customerId, array_column($customers, 'id'), true) ? $customerId : null,
        ];
        $ticketFilters = ['customer_id' => $filters['customer_id'], 'assignee' => $filters['scope'] === 'mine' ? 'me' : null];

        return Inertia::render('Dashboard', [
            'filters' => $filters,
            'customers' => $customers,
            'platform' => $platformHome ? [
                ...$platformDashboard->handle(withBackup: $user->can('platform.full_access')),
                'can' => ['manage' => $user->can('platform.tenants')],
            ] : null,
            'trends' => function () use ($on, $user, $staff, $year, $thisYear, $ticketTrend, $assetTrend, $partTrend) {
                $tickets = $on('service', 'tickets.view') ? $ticketTrend->handle($user, $year) : null;
                $assets = $on('asset', 'assets.view') ? $assetTrend->handle($user, $year) : null;
                // Parts received go beside the assets (stock is internal to the company).
                $years = range($year - AssetTrend::YEARS + 1, $year);
                $parts = $staff && $on('inventory', 'parts.view') ? $partTrend->handle($year, $years) : null;
                if ($tickets === null && $assets === null && $parts === null) {
                    return null;
                }
                // Years to pick from: from the oldest data (or the last few years) up to this one.
                $first = min(array_filter([$tickets['first_year'] ?? null, $assets['first_year'] ?? null, $parts['first_year'] ?? null, $thisYear - TicketTrend::YEARS + 1]));

                return [
                    'year' => $year,
                    'years' => range($thisYear, max($first, self::FIRST_YEAR)),
                    'tickets' => $tickets,
                    // Acquired: assets (by quantity) and parts received, side by side; null = not seen.
                    'assets' => $assets === null && $parts === null ? null : [
                        'monthly' => ['assets' => $assets['monthly'] ?? null, 'parts' => $parts['monthly'] ?? null],
                        'yearly' => ['years' => $years, 'assets' => $assets['yearly']['counts'] ?? null, 'parts' => $parts['yearly'] ?? null],
                    ],
                ];
            },
            'tickets' => $ticketsOn ? $tickets->handle($user, $ticketFilters) : null,
            'insights' => $ticketsOn ? fn () => $insights->handle($user, $ticketFilters) : null,
            'pm' => $on('maintenance', 'pm-visits.view') ? $pm->handle($user) : null,
            // Within the user's contracts.view (a customer account: its own contracts).
            'contracts' => $on('contract', 'contracts.view') ? [
                'expiring' => $contracts->handle(['phase' => 'expiring'], $user)->count(),
            ] : null,
            // Stock is internal to the company.
            'parts' => $staff && $on('inventory', 'parts.view') ? collect($parts->handle(now()->startOfMonth(), now()))->only(['low', 'out'])->all() : null,
            'surveys' => $on('survey', 'surveys.view') && $modules->enabled('service')
                && in_array($surveyScope, [PermissionCatalog::SCOPE_ALL, PermissionCatalog::SCOPE_BRANCH, PermissionCatalog::SCOPE_CUSTOMER], true)
                ? collect($surveys->handle(now()->startOfMonth(), now(),
                    $surveyScope === PermissionCatalog::SCOPE_CUSTOMER ? (int) $user->customer_id : null))->only(['average', 'answered', 'sent'])->all()
                : null,
            'can' => [
                'createTicket' => $modules->enabled('service') && $user->can('tickets.create'),
                'reports' => $on('reporting', 'reports.view'),
                'scope' => $ticketsOn && $staff,
            ],
        ]);
    }
}
