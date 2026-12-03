<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\VerifyEmailRequest;
use App\Modules\Core\Http\Resources\EmailSentResource;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\EmailVerificationService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\Response;

/**
 * GET /api/v1/email/verify/{id}/{hash} (public, signed for 60 minutes) and
 * POST /api/v1/email/verification-notification (S1-06).
 */
final class EmailVerificationController extends Controller
{
    /**
     * Sends the browser back to the frontend: `/?verified=1`, or `/?verified=0` for a bad or expired
     * signature, an id that is no user or a hash of another email, which change nothing (decision 46).
     * An empty Response with Location, the one answer the SB-08 scan accepts besides a Resource
     * (docs/packages/PK-01.md section 1).
     */
    public function verify(VerifyEmailRequest $request, string $id, string $hash, EmailVerificationService $verification): Response
    {
        $verified = $request->hasValidSignature() && $verification->verify((int) $id, $hash);

        // The frontend's one origin (FRONTEND_URL, or APP_URL on the stack), as CORS reads it.
        return new Response('', 302, ['Location' => config('cors.allowed_origins')[0].'/?verified='.($verified ? '1' : '0')]);
    }

    public function resend(#[CurrentUser] User $user, EmailVerificationService $verification): EmailSentResource
    {
        $verification->resend($user);

        return new EmailSentResource(null);
    }
}
