<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Actions\TicketBriefs;
use Illuminate\Support\Facades\DB;

/** Takes a ticket off a problem (tied by mistake); the timeline keeps that it was there. */
class UnlinkTicket
{
    public function __construct(private TicketBriefs $tickets) {}

    public function handle(User $actor, Problem $problem, string $ulid): void
    {
        $ticket = $this->tickets->handle($actor, ['ulids' => [$ulid]])[0] ?? null;
        abort_if($ticket === null, 404);

        DB::transaction(function () use ($actor, $problem, $ticket) {
            if ($problem->ticketLinks()->where('ticket_id', $ticket['id'])->delete() > 0) {
                $problem->events()->create([
                    'type' => 'ticket_unlinked', 'user_id' => $actor->id, 'user_name' => $actor->name, 'body' => $ticket['ticket_no'],
                ]);
            }
        });
    }
}
