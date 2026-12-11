<?php

namespace App\Modules\Trade\Rules;

use App\Modules\Trade\Invoices\ItemRules;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** V-20: an invoice's items are a list of 1 to ItemRules::MAX_LINES lines (decision 152 (2)), refused before a line is read. */
final class InvoiceLines implements ValidationRule
{
    public const CODE = 'invoice_lines_invalid';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > ItemRules::MAX_LINES) {
            $fail('errors.'.self::CODE)->translate();
        }
    }
}
