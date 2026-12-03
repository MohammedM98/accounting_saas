<?php

namespace App\Modules\Core\Notifications;

use App\Modules\Core\Models\User;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/**
 * The password-reset link (S1-03) in Arabic: the frontend's S1-04, /reset-password?token=…&email=…,
 * valid 60 minutes (config/auth.php). Sent from inside the queued job SendPasswordResetLink and not
 * queued again, so the plain token is in no queue payload (docs/packages/PK-02.md section 1).
 */
final class ResetPassword extends Notification
{
    public function __construct(#[SensitiveParameter] public readonly string $token)
    {
        $this->locale('ar');
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        // The frontend's one origin (FRONTEND_URL, or APP_URL on the stack), as CORS reads it.
        $url = config('cors.allowed_origins')[0].'/reset-password?'.http_build_query(['token' => $this->token, 'email' => $notifiable->email]);

        return (new MailMessage)
            ->subject(__('mail.reset.subject'))
            ->greeting(__('mail.reset.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.reset.line'))
            ->action(__('mail.reset.action'), $url)
            ->line(__('mail.reset.expires', ['minutes' => config('auth.passwords.users.expire')]))
            ->salutation(__('mail.reset.salutation'));
    }
}
