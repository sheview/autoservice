<?php

namespace App\Modules\Service\Notifications;

use App\Modules\Service\Models\Ticket;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail: what was bought is in stock and can be taken out, on its ticket when it is for one.
 * Sent synchronously from SendGoodsArrivedMail, which already runs in the tenant.
 */
class GoodsArrived extends Notification
{
    /** @param  array{no: string, item: string, company: string}  $goods */
    public function __construct(public array $goods, public ?Ticket $ticket, public string $url) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__('service.mail.goods_arrived.subject', ['no' => $this->ticket?->ticket_no ?? $this->goods['no'], 'item' => $this->goods['item']]))
            ->greeting(__('service.mail.greeting', ['name' => $notifiable->name]))
            ->line(__($this->goods['company'] === '' ? 'service.mail.goods_arrived.line' : 'service.mail.goods_arrived.line_at', $this->goods));

        return $this->ticket === null
            ? $mail->line(__('service.mail.goods_arrived.no_ticket'))->action(__('service.mail.goods_arrived.open'), $this->url)
            : $mail->line(__('service.mail.ticket', [
                'no' => $this->ticket->ticket_no,
                'title' => $this->ticket->title,
                'priority' => __("ui.tickets.priorities.{$this->ticket->priority}"),
            ]))
                ->line(__('service.mail.goods_arrived.collect'))
                ->action(__('service.mail.action'), route('service.tickets.show', $this->ticket));
    }
}
