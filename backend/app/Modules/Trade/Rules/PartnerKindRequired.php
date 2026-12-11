<?php

namespace App\Modules\Trade\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/** V-17: a party is a customer, a supplier or both; set on is_customer (partner_kind_required). */
final class PartnerKindRequired implements DataAwareRule, ValidationRule
{
    public const CODE = 'partner_kind_required';

    /** @var array<string, mixed> */
    private array $data = [];

    /** @param  array<string, mixed>  $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::on($value) && ! self::on($this->data['is_supplier'] ?? null)) {
            $fail('errors.'.self::CODE)->translate();
        }
    }

    /** A kind's switch is on: the true values Laravel's boolean rule accepts. */
    public static function on(mixed $value): bool
    {
        return in_array($value, [true, 1, '1'], true);
    }
}
