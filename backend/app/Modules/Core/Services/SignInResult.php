<?php

namespace App\Modules\Core\Services;

/** What a sign-in gives back: whether the two-factor code is still asked for (PK-02 sets true). */
final class SignInResult
{
    public function __construct(public readonly bool $twoFactor = false) {}
}
