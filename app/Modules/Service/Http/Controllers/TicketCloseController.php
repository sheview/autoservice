<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\AssetDetails;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\PartsForCheckout;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\AssetWarranty;
use App\Modules\Service\Actions\FinishTicket;
use App\Modules\Service\Actions\QuickCloseTicket;
use App\Modules\Service\Actions\RepairPresetList;
use App\Modules\Service\Actions\TicketPendingGoods;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketRemovedPart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Closing a job on a phone, on one scrolling page (QuickCloseTicket): who may finish the job
 * (TicketPolicy::resolve — the assignee or a dispatcher) may use it. Parts are asked for on an issue
 * request sent for approval, so they need the right to ask for one (canRequestParts).
 * At a desk the job is closed from the ticket page (finish), with fewer questions.
 */
class TicketCloseController extends Controller
{
    public const MAX_PHOTOS = 6;

    public const PHOTO_KB = 5120;

    public function __construct(private Modules $modules) {}

    public function show(Request $request, Ticket $ticket, RepairPresetList $presets, AssetDetails $assetDetails, PartsForCheckout $parts, AssetWarranty $assetWarranty): Response
    {
        Gate::authorize('resolve', $ticket);
        $user = $request->user();
        $asset = $ticket->asset_id ? ($assetDetails->handle([$ticket->asset_id])[$ticket->asset_id] ?? null) : null;
        $search = $request->string('part_search')->trim()->value();

        return Inertia::render('Service/Tickets/Close', [
            'ticket' => [
                ...$ticket->only(['ulid', 'ticket_no', 'title', 'status', 'contact_name', 'device_name']),
                'asset' => $asset ? $asset['asset_code'].' '.$asset['name'] : null,
                // Checked already, or the asset register's warranty date answers it on closing.
                'warranty_checked' => $ticket->warranty_checked_at !== null || $assetWarranty->handle($ticket) !== null,
                'closable' => in_array($ticket->status, QuickCloseTicket::CLOSABLE, true),
            ],
            // Not all here yet: said before closing.
            'pendingGoods' => app(TicketPendingGoods::class)->handle($ticket->id, $user),
            'presets' => $presets->handle(),
            'canRequestParts' => $this->canRequestParts($user),
            'partOptions' => fn () => $search === '' || ! $this->modules->enabled('inventory') ? [] : array_values($parts->handle(null, $search)),
            'warrantyStatuses' => Ticket::WARRANTY_STATUSES,
            'dispositions' => TicketRemovedPart::DISPOSITIONS,
            'limits' => ['photos' => self::MAX_PHOTOS, 'photo_kb' => self::PHOTO_KB],
            // The customer scores the job as they sign it off (Survey module).
            'asksRating' => $this->modules->enabled('survey'),
        ]);
    }

    public function store(Request $request, Ticket $ticket, QuickCloseTicket $close): RedirectResponse
    {
        Gate::authorize('resolve', $ticket);
        $user = $request->user();

        $data = $request->validate([
            'symptoms' => ['array', 'max:20'],
            'symptoms.*' => ['string', 'max:100'],
            'solutions' => ['array', 'max:20'],
            'solutions.*' => ['string', 'max:100'],
            'note' => ['nullable', 'string', 'max:2000'],
            'warranty_status' => ['nullable', Rule::in(Ticket::WARRANTY_STATUSES)],
            'parts' => ['array', 'max:30'],
            'parts.*.part_id' => ['required', 'integer'],
            'parts.*.qty' => ['required', 'integer', 'min:1', 'max:10000'],
            // Pieces taken out of the device: a note, not stock.
            'removed' => ['array', 'max:20'],
            'removed.*.item_name' => ['required', 'string', 'max:255'],
            'removed.*.serial_number' => ['nullable', 'string', 'max:100'],
            'removed.*.problem' => ['nullable', 'string', 'max:1000'],
            'removed.*.disposition' => ['required', Rule::in(TicketRemovedPart::DISPOSITIONS)],
            'signer_name' => ['nullable', 'string', 'max:255'],
            // PNGs drawn on the screen, as data URLs, at most about 300 KB: the technician's, then the customer's.
            'tech_signature' => ['nullable', 'string', 'starts_with:data:image/png;base64,', 'max:400000'],
            'signature' => ['nullable', 'string', 'starts_with:data:image/png;base64,', 'max:400000'],
            // Or the customer does not sign at all (gone, refused): the technician signs, and says why if they can.
            'unsigned' => ['boolean'],
            'unsigned_reason' => ['nullable', 'string', 'max:500'],
            // Or a photo of the printed job sheet the customer filled in and signed.
            'signed_sheet' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_KB],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'before' => ['array', 'max:'.self::MAX_PHOTOS],
            'before.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_KB],
            'after' => ['array', 'max:'.self::MAX_PHOTOS],
            'after.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_KB],
            // The customer's score: tapped on this phone before signing it (required then), or
            // ticked on the printed sheet that was photographed (keyed in if they did).
            ...TicketSurveyController::ratingRules(false),
        ], attributes: [...__('service.quick_close.fields'), ...__('survey.fields'), 'rating_comment' => __('survey.fields.comment')],
            messages: ['rating_comment.required_if' => __('survey.low_score_comment')]);

        if (! empty($data['parts']) && ! $this->canRequestParts($user)) {
            abort(403);
        }
        $close->handle($ticket, $user, [
            ...$data,
            'symptoms' => $data['symptoms'] ?? [],
            'solutions' => $data['solutions'] ?? [],
            'unsigned' => (bool) ($data['unsigned'] ?? false),
        ], ['before' => $request->file('before', []), 'after' => $request->file('after', []), 'signed_sheet' => $request->file('signed_sheet')]);

        return redirect()->route('service.tickets.show', $ticket)->with('success', __('service.quick_close.done', ['no' => $ticket->ticket_no])
            .(empty($data['parts']) ? '' : ' '.__('service.quick_close.parts_requested')));
    }

    /** Closing from the ticket page (components/TicketCloseDialog.vue). */
    public function finish(Request $request, Ticket $ticket, FinishTicket $finish): RedirectResponse
    {
        Gate::authorize('resolve', $ticket);
        $data = $request->validate([
            'cause' => ['required', 'string', 'max:5000'],
            'approver_name' => ['required', 'string', 'max:255'],
            'warranty_status' => ['nullable', Rule::in(Ticket::WARRANTY_STATUSES)],
            'signed_sheet' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:'.self::PHOTO_KB],
        ], attributes: [...__('service.quick_close.fields'), 'cause' => __('service.quick_close.solutions'), 'signed_sheet' => __('ui.photos.field')]);

        $finish->handle($ticket, $request->user(), $data, $request->file('signed_sheet'));

        return back()->with('success', __('service.tickets.moved.resolve'));
    }

    /** Parts (Inventory module) are asked for on an issue request (Asset module): staff who may ask for one. */
    public static function canRequestParts(User $user): bool
    {
        return app(Modules::class)->enabled('inventory') && $user->customer_id === null
            && ($user->can('asset-checkouts.request') || $user->can('asset-checkouts.create'));
    }
}
