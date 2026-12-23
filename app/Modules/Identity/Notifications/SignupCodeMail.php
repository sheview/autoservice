<?php

namespace App\Modules\Identity\Notifications;

use App\Modules\Identity\Support\SignupVerification;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The code that proves an e-mail belongs to the person signing up (SendSignupCode).
 */
class SignupCodeMail extends Notification
{
    public function __construct(#[\SensitiveParameter] public string $code, public string $company) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('identity.signup_mail.code.subject', ['company' => $this->company]))
            ->greeting(__('identity.signup_mail.greeting_admin'))
            ->line(__('identity.signup_mail.code.line', ['company' => $this->company]))
            ->line('**'.$this->code.'**')
            ->line(__('identity.signup_mail.code.detail', ['minutes' => SignupVerification::CODE_MINUTES]));
    }
}
