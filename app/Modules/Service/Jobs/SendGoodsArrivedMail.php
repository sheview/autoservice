<?php

namespace App\Modules\Service\Jobs;

use App\Modules\Identity\Actions\FindUsers;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Notifications\GoodsArrived;
use App\Modules\Tenancy\Concerns\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Notification;

/**
 * Sends GoodsArrived to users of the tenant the job was dispatched in.
 */
class SendGoodsArrivedMail implements ShouldQueue
{
    use Dispatchable, InteractsWithTenant, Queueable;

    /**
     * @param  list<int>  $userIds
     * @param  array{no: string, item: string, company: string}  $goods
     */
    public function __construct(
        public array $userIds,
        public array $goods,
        public ?int $ticketId,
        public string $url,
    ) {}

    public function handle(FindUsers $findUsers): void
    {
        $users = $findUsers->handle($this->userIds);

        if ($users->isNotEmpty()) {
            Notification::sendNow($users, new GoodsArrived($this->goods, $this->ticketId ? Ticket::find($this->ticketId) : null, $this->url));
        }
    }
}
