<?php

namespace App\Modules\Asset\Listeners;

use App\Modules\Asset\Actions\ReceiveTicketCheckouts;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Events\TicketStatusChanged;

/**
 * Closing the job is the technician's word that the things handed out for it were received.
 */
class ReceiveGoodsOfClosedTicket
{
    public function __construct(private ReceiveTicketCheckouts $receive) {}

    public function handle(TicketStatusChanged $event): void
    {
        $actor = $event->closed() && $event->actorId !== null ? User::query()->find($event->actorId) : null;
        if ($actor !== null) {
            $this->receive->handle((int) $event->ticket->id, $actor);
        }
    }
}
