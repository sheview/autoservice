<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use App\Modules\Service\Actions\TicketBriefs;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ties tickets to a problem: only those the user can see. One already tied is left as it is.
 */
class LinkTickets
{
    public function __construct(private TicketBriefs $tickets) {}

    /** @param  list<string>  $ulids */
    public function handle(User $actor, Problem $problem, array $ulids): void
    {
        $ulids = array_values(array_unique($ulids));
        $found = $this->tickets->handle($actor, ['ulids' => $ulids]);
        if (count($found) !== count($ulids)) {
            throw ValidationException::withMessages(['tickets' => __('problem.ticket_not_found')]);
        }

        DB::transaction(function () use ($actor, $problem, $found) {
            $added = array_filter($found, fn (array $ticket) => $problem->ticketLinks()->firstOrCreate(['ticket_id' => $ticket['id']])->wasRecentlyCreated);
            if ($added !== []) {
                $problem->events()->create([
                    'type' => 'tickets_linked', 'user_id' => $actor->id, 'user_name' => $actor->name,
                    'body' => implode(', ', array_column($added, 'ticket_no')),
                ]);
            }
        });
    }
}
