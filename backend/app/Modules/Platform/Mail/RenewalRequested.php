<?php

namespace App\Modules\Platform\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A company's renewal request (S5-01) to the platform owner, queued after the request's transaction
 * commits. It carries plain values, not models, so the worker needs no company context. A mail that
 * fails is written to the log with the whole request, so it is never lost silently (lookahead Q-10-09).
 */
final class RenewalRequested extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $tenantId,
        public readonly string $company,
        public readonly string $sender,
        public readonly string $senderEmail,
        public readonly ?string $senderPhone,
        public readonly string $plan,
        public readonly string $billingCycle,
        public readonly ?string $text,
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(replyTo: [$this->senderEmail], subject: 'طلب تجديد اشتراك: '.$this->company);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.renewal-requested', with: ['cycle' => $this->billingCycle === 'yearly' ? 'سنوي' : 'شهري']);
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        return ['tenant_id' => $this->tenantId, 'company' => $this->company, 'sender' => $this->sender,
            'sender_email' => $this->senderEmail, 'sender_phone' => $this->senderPhone, 'plan' => $this->plan,
            'billing_cycle' => $this->billingCycle, 'message' => $this->text];
    }

    public function failed(Throwable $e): void
    {
        Log::error('Renewal request email failed: '.$e->getMessage(), $this->details());
    }
}
