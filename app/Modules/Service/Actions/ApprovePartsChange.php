<?php

namespace App\Modules\Service\Actions;

use App\Modules\Platform\Actions\SendAlert;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Models\TicketFieldLink;
use App\Modules\Service\Support\TicketViewLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Before the repair, on the job's on-site form (ours or an outside technician's), or through a
 * "parts" link sent to them: the customer signs on the screen to approve the parts to be changed. Kept on the ticket (the parts, why, who
 * signed and when, the signature) for the staff to draw the parts from stock on; several may be
 * signed on one job. Never moves the job. Kept in the ticket's history; the company's alerts hear of it.
 */
class ApprovePartsChange
{
    public function __construct(private RecordTicketEvent $recordEvent) {}

    /**
     * On a "parts" link the parts and why are the technician's, as written on the link.
     *
     * @param  array{parts?: string|null, reason?: string|null, signer_name: string, signature: string}  $data  validated
     */
    public function handle(TicketFieldLink $link, array $data): Ticket
    {
        $asked = $link->mode === TicketFieldLink::MODE_PARTS;
        if (! $link->usable() || ! ($link->isWork() || $asked)) {
            throw ValidationException::withMessages(['link' => __('service.field_links.unusable')]);
        }
        // A link sent to the customer is answered once; the technician sends another for more parts.
        if ($asked && $link->submitted_at !== null) {
            throw ValidationException::withMessages(['link' => __('service.parts_approval.already')]);
        }
        if ($asked) {
            $data = ['parts' => $link->parts_request, 'reason' => $link->parts_reason] + $data;
        }
        if (blank($data['parts'] ?? null)) {
            throw ValidationException::withMessages(['parts' => __('validation.required', ['attribute' => __('service.parts_approval.fields.parts')])]);
        }
        $png = base64_decode(substr($data['signature'], strlen('data:image/png;base64,')), true);
        if ($png === false || $png === '') {
            throw ValidationException::withMessages(['signature' => __('service.field_links.signature_required')]);
        }

        $by = __('service.field_links.by', ['name' => $link->holder_name, 'company' => $link->holder_company ?? '-']);
        $parts = trim($data['parts']);
        $signer = trim($data['signer_name']);

        $ticket = DB::transaction(function () use ($link, $data, $png, $by, $parts, $signer) {
            $ticket = Ticket::query()->lockForUpdate()->findOrFail($link->ticket_id);

            $ticket->addMediaFromString($png)->usingFileName('parts-approval.png')
                ->withCustomProperties([
                    'parts' => $parts,
                    'reason' => filled($data['reason'] ?? null) ? trim($data['reason']) : null,
                    'signer' => $signer,
                    'signed_at' => now()->toIso8601String(),
                    // Who asked: the technician of the form, or who sent the customer the link.
                    'technician' => $link->mode === TicketFieldLink::MODE_PARTS ? $link->created_by_name : $link->holder_name,
                    'by' => $by,
                ])
                ->toMediaCollection(Ticket::PARTS_APPROVAL);

            $this->recordEvent->handle($ticket, TicketEvent::TYPE_UPDATED, null, [
                'user_name' => $by,
                'body' => __('service.parts_approval.event', ['name' => $signer, 'parts' => $parts]),
                'is_internal' => true,
            ]);
            $link->update(['submitted_at' => now(), 'reviewed_at' => null, 'reviewed_by_name' => null]);

            return $ticket;
        });

        app(SendAlert::class)->handle('ticket_field_reported', [
            'no' => $ticket->ticket_no,
            'title' => $ticket->title,
            'actor' => $by,
        ], TicketViewLink::url($ticket));

        return $ticket;
    }
}
