<?php

namespace App\Support;

use InvalidArgumentException;

/** A value that is not an amount (R-09): a float, an exponent, more decimals than allowed. */
final class InvalidAmount extends InvalidArgumentException
{
    public static function of(mixed $value): self
    {
        return new self('Not an amount: '.(is_string($value) ? '"'.mb_strimwidth($value, 0, 40, '…').'"' : get_debug_type($value)));
    }
}
