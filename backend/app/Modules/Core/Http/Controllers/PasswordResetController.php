<?php

namespace App\Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Requests\ForgotPasswordRequest;
use App\Modules\Core\Http\Requests\ResetPasswordRequest;
use App\Modules\Core\Http\Resources\EmailSentResource;
use App\Modules\Core\Http\Resources\PasswordResetResource;
use App\Modules\Core\Services\PasswordResetService;

/** POST /api/v1/forgot-password (S1-03) and POST /api/v1/reset-password (S1-04), both public (SB-01). */
final class PasswordResetController extends Controller
{
    /** Always the same answer, sent: true, whether or not the email is a user's. */
    public function forgot(ForgotPasswordRequest $request, PasswordResetService $resets): EmailSentResource
    {
        $resets->send($request->string('email')->toString());

        return new EmailSentResource(null);
    }

    public function reset(ResetPasswordRequest $request, PasswordResetService $resets): PasswordResetResource
    {
        $resets->reset($request->string('token')->toString(), $request->string('email')->toString(), $request->string('password')->toString());

        return new PasswordResetResource(null);
    }
}
