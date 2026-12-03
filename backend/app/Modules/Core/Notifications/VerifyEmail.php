<?php

namespace App\Modules\Core\Notifications;

use App\Modules\Core\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * The email-verification link (S1-02, S1-06), queued, and only once the caller's transaction has
 * committed. The link is GET /api/v1/email/verify/{id}/{hash}, signed and valid 60 minutes; the
 * route, named verification.verify, is PK-01-P3-04's. It carries the User, not only ids as the
 * jobs of conventions C3 do, and runs without WithTenant (which reads a job's tenantId, not a
 * notification's): Laravel restores the user without scopes, and toMail reads only the user's own
 * fields. A change that reads company data here must set the company first.
 */
final class VerifyEmail extends Notification implements ShouldQueue
{
    use Queueable;

    public const MINUTES = 60;

    public function __construct()
    {
        $this->afterCommit();
        $this->locale('ar');
    }

    /** @return list<string> */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(self::MINUTES), [
            'id' => $notifiable->id,
            'hash' => sha1($notifiable->email),
        ]);

        return (new MailMessage)
            ->subject(__('mail.verify.subject'))
            ->greeting(__('mail.verify.greeting', ['name' => $notifiable->name]))
            ->line(__('mail.verify.line'))
            ->action(__('mail.verify.action'), $url)
            ->line(__('mail.verify.expires', ['minutes' => self::MINUTES]))
            ->salutation(__('mail.verify.salutation'));
    }
}
