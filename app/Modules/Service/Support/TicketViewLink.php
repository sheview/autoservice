<?php

namespace App\Modules\Service\Support;

use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Service\Models\Ticket;
use Carbon\CarbonInterface;

/**
 * A read-only link to one ticket, opened on a phone without signing in: put in the company's
 * alerts (LINE, Telegram, e-mail) and the ticket e-mails, so whoever gets them sees the job as an
 * outside technician does — nothing can be changed through it.
 *
 * Nothing is stored: the link carries a signature of the company and the ticket made with the
 * app key (HMAC), so it cannot be guessed or moved to another ticket. It works while the job is
 * open and for DAYS_AFTER_CLOSE days after it was closed or cancelled.
 */
class TicketViewLink
{
    public const DAYS_AFTER_CLOSE = 7;

    public const LENGTH = 40;

    public static function url(Ticket $ticket): string
    {
        return PublicUrl::forTenant($ticket->tenant, "/view/{$ticket->ulid}/".self::signature($ticket));
    }

    public static function signature(Ticket $ticket): string
    {
        return substr(hash_hmac('sha256', "ticket-view:{$ticket->tenant_id}:{$ticket->ulid}", (string) config('app.key')), 0, self::LENGTH);
    }

    /** The signature is the ticket's, and the job is open or not long closed. */
    public static function valid(Ticket $ticket, string $signature): bool
    {
        return hash_equals(self::signature($ticket), $signature) && ! self::expired($ticket);
    }

    private static function expired(Ticket $ticket): bool
    {
        $ended = match ($ticket->status) {
            Ticket::STATUS_CLOSED => $ticket->closed_at ?? $ticket->updated_at,
            Ticket::STATUS_CANCELLED => $ticket->cancelled_at ?? $ticket->updated_at,
            default => null,
        };

        return $ended instanceof CarbonInterface && $ended->copy()->addDays(self::DAYS_AFTER_CLOSE)->isPast();
    }
}
