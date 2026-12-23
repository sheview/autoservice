<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\IssuePurchaseToTicket;
use App\Modules\Platform\CrossTenant\SharedPurchases;
use App\Modules\Service\Models\Ticket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * What was bought for a job and is in stock, taken out from the ticket page with one press: from
 * this company's stock (purchase), or from the central purchaser of the checkout group (link).
 */
class TicketPurchaseController extends Controller
{
    public function store(Request $request, Ticket $ticket, IssuePurchaseToTicket $issue, SharedPurchases $shared): RedirectResponse
    {
        Gate::authorize('view', $ticket);
        $user = $request->user();
        abort_unless(TicketCloseController::canRequestParts($user) && in_array($ticket->status, TicketPartController::STATUSES, true), 403);

        $data = $request->validate([
            'purchase' => ['required_without:link', 'nullable', 'integer'],
            'link' => ['nullable', 'integer'],
        ]);

        if (! empty($data['link'])) {
            $link = $shared->collect($user, (int) $data['link'], $ticket->only(['id', 'ticket_no']));

            return back()->with('success', __('service.purchases.collected_from', ['no' => $link->target_label, 'company' => $link->targetTenant?->name]));
        }

        $checkout = $issue->handle((int) $data['purchase'], $ticket->only(['id', 'ticket_no', 'contract_id']), $user);

        return back()->with('success', __('service.purchases.collected', ['no' => $checkout->request_no]));
    }
}
