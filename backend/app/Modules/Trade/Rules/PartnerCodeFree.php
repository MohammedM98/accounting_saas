<?php

namespace App\Modules\Trade\Rules;

use App\Modules\Trade\Models\Partner;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * V-17: no other party of the current company holds the code; $ignore is the party being edited.
 * Answers partner_code_taken (ApiException::fromValidation reads CODE); the unique key (tenant_id,
 * code) refuses two saves at once, and PartnerService answers it the same way.
 */
final class PartnerCodeFree implements ValidationRule
{
    public const CODE = 'partner_code_taken';

    public function __construct(private readonly ?int $ignore) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (Partner::query()->where('code', $value)->when($this->ignore, fn ($q, int $id) => $q->whereKeyNot($id))->exists()) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}
