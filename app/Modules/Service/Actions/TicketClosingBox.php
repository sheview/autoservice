<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;

/**
 * What the box that closes a job at a desk shows (components/TicketCloseDialog.vue, saved by
 * FinishTicket), on the ticket page and the ticket list; null = not now, or not by this user.
 */
class TicketClosingBox
{
    public function __construct(private AssetWarranty $assetWarranty, private RepairPresetList $presets, private TicketPendingGoods $pendingGoods) {}

    /** @return array<string, mixed>|null */
    public function handle(Ticket $ticket, User $user): ?array
    {
        if (! in_array($ticket->status, QuickCloseTicket::CLOSABLE, true) || ! $user->can('resolve', $ticket)) {
            return null;
        }

        return [
            ...$ticket->only(['ulid', 'ticket_no']),
            'cause' => (string) $ticket->cause,
            'approver' => (string) ($ticket->approver_name ?: $ticket->contact_name),
            // A registered device with a warranty date answers it by itself.
            'asks_warranty' => $ticket->warranty_checked_at === null && $this->assetWarranty->handle($ticket) === null,
            'warranty_statuses' => Ticket::WARRANTY_STATUSES,
            'solutions' => $this->presets->handle()['solution'],
            'pending_goods' => $this->pendingGoods->handle($ticket->id, $user),
        ];
    }
}
