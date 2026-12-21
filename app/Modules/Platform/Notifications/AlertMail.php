<?php

namespace App\Modules\Platform\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * An alert (AlertSender) as an e-mail to the addresses the company set, with its pictures shown in it.
 */
class AlertMail extends Notification
{
    /**
     * @param  list<string>  $photos  public addresses of pictures
     */
    public function __construct(public string $title, public string $body, public ?string $url = null, public array $photos = []) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->title);
        foreach (preg_split('/\R/', $this->body) as $line) {
            $mail->line($line);
        }

        $mail = $this->url ? $mail->action(__('alerts.open'), $this->url) : $mail;
        foreach ($this->photos as $i => $photo) {
            // The picture in the mail, linking to itself in full size.
            $mail->line(new HtmlString('<a href="'.e($photo).'"><img src="'.e($photo).'" alt="'.e(__('alerts.photo', ['n' => $i + 1])).'" style="max-width:100%;border-radius:8px"></a>'));
        }

        return $mail;
    }
}
