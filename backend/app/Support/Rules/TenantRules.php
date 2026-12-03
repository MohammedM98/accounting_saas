<?php

namespace App\Support\Rules;

use App\Support\TenantContext;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * The exists and unique rules of a Form Request, limited to the current company (SB-03): an id of
 * another company does not exist, and a value another company uses is still free. Built inside the
 * request, so with no company set they throw MissingTenant.
 */
final class TenantRules
{
    /** The value is the id of a row of $table in the current company. */
    public static function exists(string $table): Exists
    {
        return Rule::exists($table, 'id')->where('tenant_id', app(TenantContext::class)->id());
    }

    /** No other row of $table in the current company holds the value in the field's column; $ignore is the row being edited. */
    public static function unique(string $table, ?int $ignore = null): Unique
    {
        return Rule::unique($table)->where('tenant_id', app(TenantContext::class)->id())->ignore($ignore);
    }
}
