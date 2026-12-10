<?php

namespace App\Modules\Platform\Services;

use App\Modules\Core\Models\User;
use App\Modules\Platform\Mail\RenewalRequested;
use App\Modules\Platform\Models\Plan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * POST /api/v1/subscription/renewal-request (S5-01): queues one email to the platform owner and writes
 * no row; the email is the record. Sent to the contact address of config/platform.php, else to the
 * platform owner's own address; with neither, the request goes to the log, so it is never lost (decision 101).
 */
final class RenewalRequests
{
    /** @param  array{plan_id: int|string, billing_cycle: string, message?: string|null}  $data */
    public function send(User $sender, array $data): void
    {
        $tenant = $sender->tenant ?? throw new \LogicException('A renewal request needs a company.');
        $mail = new RenewalRequested($tenant->id, $tenant->name, $sender->name, $sender->email, $sender->phone,
            Plan::query()->findOrFail($data['plan_id'])->name_ar, $data['billing_cycle'],
            $data['message'] ?? null);

        $to = config('platform.contact.email') ?? User::forSignIn()->where('is_platform_owner', true)->value('email');
        if (is_string($to)) {
            Mail::to($to)->queue($mail);
        } else {
            Log::error('Renewal request with no platform address to send it to.', $mail->details());
        }
    }
}
