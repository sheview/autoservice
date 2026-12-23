<?php

namespace App\Modules\Identity\Notifications;

use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Support\SignupStartLink;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * E-mail about a request for an account; $kind picks the text (lang identity.signup_mail).
 * Sent synchronously from SendAccountRequestMail, which already runs in the tenant.
 */
class AccountRequestMail extends Notification
{
    public function __construct(
        public AccountRequest $request,
        public string $kind,
        public string $company,
        public ?string $url = null,
        public ?string $loginEmail = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $replace = [
            'name' => $this->request->name,
            'email' => $this->request->email,
            'phone' => $this->request->phone,
            'position' => $this->request->position ?? '-',
            'company' => $this->company,
            'reason' => $this->request->reject_reason ?? '-',
            'login' => $this->loginEmail ?? $this->request->email,
            'days' => SignupStartLink::DAYS,
        ];
        $text = "identity.signup_mail.{$this->kind}";

        $mail = (new MailMessage)
            ->subject(__("{$text}.subject", $replace))
            ->greeting(__($this->kind === 'submitted' ? 'identity.signup_mail.greeting_admin' : 'identity.signup_mail.greeting', $replace))
            ->line(__("{$text}.line", $replace))
            ->line(__("{$text}.detail", $replace));

        return $this->url === null ? $mail : $mail->action(__("{$text}.action"), $this->url);
    }
}
