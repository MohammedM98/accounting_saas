<?php

namespace App\Support;

/**
 * V-09: the base currency is fixed once the company has a booked entry. PK-05 answers it from the
 * journal; until then nothing can be booked, so it is always open.
 */
final class BaseCurrencyLock
{
    public function locked(): bool
    {
        return false;
    }
}
