<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Service\Actions\CreateFieldLink;
use App\Modules\Service\Actions\OpenOwnFieldLink;
use App\Modules\Service\Actions\ReviewFieldReports;
use App\Modules\Service\Actions\RevokeFieldLink;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketFieldLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * A ticket's links for working without an account (made, stopped, and what came back marked as
 * checked): by whoever may change the ticket (the helpdesk, the technician assigned).
 */
class TicketFieldLinkController extends Controller
{
    public function store(Request $request, Ticket $ticket, CreateFieldLink $create): RedirectResponse
    {
        Gate::authorize('update', $ticket);
        $data = $request->validate([
            'mode' => ['required', Rule::in(TicketFieldLink::MODES)],
            'holder_name' => ['required', 'string', 'max:255'],
            'holder_company' => ['required', 'string', 'max:255'],
            // A number to call back: 9 digits at least (a Bangkok line), spaces and dashes allowed.
            'holder_phone' => ['required', 'string', 'max:50', 'regex:/^\+?[0-9][0-9\s\-()]{7,}[0-9]$/'],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.TicketFieldLink::MAX_DAYS],
            // A "parts" link: what the customer is asked to approve.
            'parts_request' => ['nullable', 'required_if:mode,'.TicketFieldLink::MODE_PARTS, 'string', 'max:1000'],
            'parts_reason' => ['nullable', 'string', 'max:1000'],
        ], [], __('service.field_links.fields'));

        $create->handle($ticket, $data, $request->user());

        return back()->with('success', __('service.field_links.created'));
    }

    /** Our own technician opens the job's on-site form, in their name (on this phone, iPad or computer). */
    public function own(Request $request, Ticket $ticket, OpenOwnFieldLink $open): SymfonyResponse
    {
        Gate::authorize('update', $ticket);
        $link = $open->handle($ticket, $request->user());

        return Inertia::location(PublicUrl::forTenant($ticket->tenant, '/job/'.$link->token));
    }

    public function revoke(Request $request, Ticket $ticket, int $link, RevokeFieldLink $revoke): RedirectResponse
    {
        Gate::authorize('update', $ticket);
        $revoke->handle(TicketFieldLink::query()->where('ticket_id', $ticket->id)->findOrFail($link), $request->user());

        return back()->with('success', __('service.field_links.revoked'));
    }

    public function review(Request $request, Ticket $ticket, ReviewFieldReports $review): RedirectResponse
    {
        Gate::authorize('update', $ticket);
        $review->handle($ticket, $request->user());

        return back()->with('success', __('service.field_links.reviewed'));
    }
}
