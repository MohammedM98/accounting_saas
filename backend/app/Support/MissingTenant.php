<?php

namespace App\Support;

use LogicException;

/** Company-owned data was read or written with no company in TenantContext (R-08). */
final class MissingTenant extends LogicException
{
    public static function make(): self
    {
        return new self('No company is set in TenantContext; run this code inside TenantContext::run.');
    }
}
