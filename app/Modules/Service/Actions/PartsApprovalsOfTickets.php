<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;

/**
 * The customers' approvals of parts to be changed on these tickets, oldest first: the parts, why,
 * who signed and when, through whom. The signature's picture only for a viewer who may see the
 * ticket (url null otherwise). For the ticket page and the issue requests that refer to the jobs.
 */
class PartsApprovalsOfTickets
{
    /**
     * @param  list<int>  $ticketIds
     * @return list<array{id: int, ticket_ulid: string, ticket_no: string, parts: string|null, reason: string|null,
     *     signer: string|null, signed_at: string|null, technician: string|null, url: string|null}>
     */
    public function handle(array $ticketIds, User $viewer): array
    {
        if ($ticketIds === []) {
            return [];
        }

        return Ticket::query()->whereIn('id', $ticketIds)->with('media')->orderBy('id')->get()
            ->flatMap(function (Ticket $ticket) use ($viewer) {
                $canView = $viewer->can('view', $ticket);

                return $ticket->getMedia(Ticket::PARTS_APPROVAL)->map(fn ($media) => [
                    'id' => $media->id,
                    'ticket_ulid' => $ticket->ulid,
                    'ticket_no' => $ticket->ticket_no,
                    'parts' => $media->getCustomProperty('parts'),
                    'reason' => $media->getCustomProperty('reason'),
                    'signer' => $media->getCustomProperty('signer'),
                    'signed_at' => $media->getCustomProperty('signed_at'),
                    'technician' => $media->getCustomProperty('technician'),
                    'url' => $canView ? route('service.tickets.media', [$ticket, $media->id]) : null,
                ]);
            })->values()->all();
    }
}
