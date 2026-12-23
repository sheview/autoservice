<?php

namespace App\Modules\Service\Actions;

use App\Modules\Service\Jobs\SendGoodsArrivedMail;
use App\Modules\Service\Models\Ticket;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What was bought for a job is in stock: a note on its ticket, and an e-mail to whoever asked for it
 * and to the technician of the ticket, with the way to the ticket, where one press takes it out.
 * Whoever put it into stock is not e-mailed about it. Runs in the company of the ticket.
 */
class TellGoodsArrived
{
    public function __construct(private NoteOnTicket $note, private TenantContext $context) {}

    /**
     * @param  array{no: string, item: string, qty: int, unit: string|null, company: string|null}  $goods  company: whose stock it is in, when not ours
     * @param  string  $url  where to go when it is for no open ticket
     */
    public function handle(array $goods, ?int $ticketId, ?int $requesterId, ?int $actorId, string $url): void
    {
        $ticket = $ticketId === null ? null : Ticket::find($ticketId);
        $open = $ticket !== null && in_array($ticket->status, Ticket::OPEN_STATUSES, true);
        $what = [
            'no' => $goods['no'],
            'item' => trim("{$goods['item']} × {$goods['qty']} {$goods['unit']}"),
            'company' => $goods['company'] ?? '',
        ];

        if ($ticket !== null) {
            $this->note->handle($ticket->id, __($goods['company'] === null ? 'service.purchases.arrived_note' : 'service.purchases.arrived_note_at', $what));
        }

        $to = array_values(array_unique(array_filter(
            [$requesterId, $open ? $ticket->assignee_id : null],
            fn (?int $id) => $id !== null && $id !== $actorId,
        )));
        if ($to !== []) {
            // The job belongs to the company it is queued in. Bought by another company, the transaction
            // ends back in that one, so this company is kept for when it does.
            $tenant = $this->context->tenant();
            DB::afterCommit(fn () => $this->context->run($tenant, function () use ($to, $what, $open, $ticket, $url): void {
                // Not returned: a pending dispatch is queued when it is let go, which must be in here.
                SendGoodsArrivedMail::dispatch($to, $what, $open ? $ticket->id : null, $url);
            }));
        }
    }
}
