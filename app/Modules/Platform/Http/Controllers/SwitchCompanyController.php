<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Actions\SwitchCompany;
use App\Modules\Platform\Actions\TicketCompanies;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * "เปลี่ยนบริษัท": log in as the person's own row of another company (SwitchCompany).
 * With then=ticket (the choice of company on the ticket form) it goes on to that form there.
 */
class SwitchCompanyController extends Controller
{
    public function __invoke(Request $request, Tenant $tenant, SwitchCompany $switch, TicketCompanies $ticketCompanies): RedirectResponse
    {
        $account = $switch->handle($request->user(), $tenant);

        Auth::guard('web')->login($account);
        $request->session()->regenerate();

        if ($request->input('then') === 'ticket' && $ticketCompanies->canOpen($account, $tenant)) {
            // Chosen just now: the form there does not ask again (TicketController::create).
            return redirect()->to($this->pageIn($request, $tenant, 'service.tickets.create'))->with('ticket_company', $tenant->ulid);
        }

        return redirect()->to($this->pageIn($request, $tenant, 'dashboard'));
    }

    /**
     * On a company's own host ({sub}.{central domain}) a page of the new company is on its
     * host; on a shared host it is the same address.
     */
    private function pageIn(Request $request, Tenant $tenant, string $route): string
    {
        $host = $request->getHost();

        foreach (config('tenancy.central_domains') as $central) {
            if (Str::endsWith($host, '.'.$central)) {
                $port = $request->getPort() && ! in_array($request->getPort(), [80, 443], true) ? ':'.$request->getPort() : '';

                return $request->getScheme()."://{$tenant->subdomain}.{$central}{$port}".route($route, [], false);
            }
        }

        return route($route);
    }
}
