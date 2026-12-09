<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Services\RegistrationService;
use App\Support\Rules\PasswordRule;
use App\Support\Rules\UniqueEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The form of S1-02. Only the fields listed here reach the service (SB-04). */
final class RegisterRequest extends FormRequest
{
    /** A public route (SB-01): anyone may register a company. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'company' => ['required', 'array'],
            'company.name' => ['required', 'string', 'max:150'],
            'company.legal_name' => ['nullable', 'string', 'max:200'],
            'company.tax_number' => ['nullable', 'string', 'max:30'],
            'company.base_currency_code' => ['required', 'string', Rule::in(array_keys(RegistrationService::CURRENCIES))],
            'user' => ['required', 'array'],
            'user.name' => ['required', 'string', 'max:150'],
            'user.email' => ['required', 'string', 'ascii', 'email', 'max:191', new UniqueEmail],
            'user.phone' => ['nullable', 'string', 'max:30'],
            'user.password' => ['required', 'string', 'confirmed', new PasswordRule],
        ];
    }
}
