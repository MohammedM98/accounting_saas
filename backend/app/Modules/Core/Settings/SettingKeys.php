<?php

namespace App\Modules\Core\Settings;

/**
 * The keys of database tenant_settings that PUT /api/v1/settings accepts, each with its own rule
 * (S1-12 part 2, decision 69), in the order of S1-12. logo_path and default_branch_id are set by
 * their own routes (the logo, S1-11), and the two tax keys join here with PK-06, which creates
 * taxes and checks the ids with TenantRules; until then each is refused as an unknown key.
 */
final class SettingKeys
{
    /** What GET answers for a key the company has no row for. */
    public const DEFAULTS = ['fiscal_year_start_month' => 1, 'require_two_factor' => false];

    /** @return array<string, list<string>> */
    public static function rules(): array
    {
        return [
            'company_address' => ['nullable', 'string', 'max:500'],
            'company_phone' => ['nullable', 'string', 'max:30'],
            'company_email' => ['nullable', 'string', 'email', 'max:191'],
            'invoice_footer' => ['nullable', 'string', 'max:500'],
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
            'require_two_factor' => ['required', 'boolean'],
        ];
    }

    /** A validated value as it is stored: the month a number, the switch a boolean, the rest as given. */
    public static function cast(string $key, mixed $value): mixed
    {
        return match ($key) {
            'fiscal_year_start_month' => (int) $value,
            'require_two_factor' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            default => $value,
        };
    }
}
