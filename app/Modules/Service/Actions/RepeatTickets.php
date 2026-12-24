<?php

namespace App\Modules\Service\Actions;

use App\Modules\Service\Models\Ticket;

/**
 * The other tickets of the same device (the asset, or the serial typed for one not in the system)
 * opened in the DAYS before this one, cancelled ones and reports not checked yet left out.
 */
class RepeatTickets
{
    public const DAYS = 90;

    /** @return list<int> ticket ids */
    public function handle(int $ticketId): array
    {
        $ticket = Ticket::find($ticketId);
        if ($ticket === null || ($ticket->asset_id === null && blank($ticket->device_serial))) {
            return [];
        }

        return Ticket::query()
            ->whereKeyNot($ticket->id)
            ->when($ticket->asset_id !== null,
                fn ($q) => $q->where('asset_id', $ticket->asset_id),
                fn ($q) => $q->whereNull('asset_id')->where('device_serial', $ticket->device_serial)->where('customer_id', $ticket->customer_id))
            ->whereNotIn('status', [Ticket::STATUS_CANCELLED, Ticket::STATUS_PENDING_REVIEW])
            ->whereBetween('created_at', [$ticket->created_at->copy()->subDays(self::DAYS), $ticket->created_at])
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }
}
