<?php

namespace App\Modules\Core\Jobs;

use App\Modules\Core\Services\PasswordResetService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The work of POST /api/v1/forgot-password, after the answer (PasswordResetService::deliver). It runs
 * as no company: the user is read by email through User::forSignIn(), so it carries the email, not
 * a company id, and needs no WithTenant.
 */
final class SendPasswordResetLink implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $email) {}

    public function handle(PasswordResetService $resets): void
    {
        $resets->deliver($this->email);
    }
}
