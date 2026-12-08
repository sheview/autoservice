<?php

namespace App\Modules\Survey\Actions;

use App\Modules\Survey\Models\TicketSurvey;

/**
 * Called by the Service module when the customer says a resolved job is not done after all
 * (reject): the score given when they signed it off was of a job that was not finished, so it is
 * cleared and asked again at the next sign-off. The survey row stays (its link keeps working).
 */
class ResetTicketSurvey
{
    public function handle(int $ticketId): void
    {
        TicketSurvey::query()->where('ticket_id', $ticketId)->whereNotNull('answered_at')->update([
            'score' => null,
            'comment' => null,
            'answered_at' => null,
            'answered_by' => null,
            'answered_name' => null,
            'on_paper' => false,
        ]);
    }
}
