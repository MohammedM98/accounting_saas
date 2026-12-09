<?php

namespace App\Modules\Core\Jobs;

use App\Modules\Core\Services\PasswordResetService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The work of POST /api/v1/forgot-password, after the answer (PasswordResetService::deliver). It runs
 * as no company: the user is read by email through User::forSignIn(), so it carries the email, not
 * a company id, and needs no WithTenant. It carries the time it was asked for too, so a link asked for
 * before the password changed is not written after the change (AUDIT-FX-02).
 */
final class SendPasswordResetLink implements ShouldQueue
{
    use Queueable;

    /** When the link was asked for, in milliseconds. */
    public readonly int $askedAt;

    public function __construct(public readonly string $email)
    {
        $this->askedAt = now()->getTimestampMs();
    }

    public function handle(PasswordResetService $resets): void
    {
        $resets->deliver($this->email, $this->askedAt);
    }
}
