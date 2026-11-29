<?php

namespace Tests\Arch\fixtures\codes\Rules;

/** A rule whose code has no line in lang/ar/errors.php: its 422 would become a 500. */
class Unknown
{
    public const CODE = 'no_such_code';
}
