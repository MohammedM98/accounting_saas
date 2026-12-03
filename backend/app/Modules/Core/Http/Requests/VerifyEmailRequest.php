<?php

namespace App\Modules\Core\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The email link of S1-06 (public, SB-01). It has no input but the path; it is here so the controller
 * can check the link's signature itself and send a bad or expired link back to the frontend instead
 * of the `signed` middleware's 403 JSON (decision 46).
 */
final class VerifyEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
