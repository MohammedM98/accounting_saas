<?php

namespace App\Modules\Core\Settings;

use App\Support\Rules\TenantRules;

/**
 * The keys of database tenant_settings that PUT /api/v1/settings accepts, each with its own rule
 * (S1-12 part 2, decision 69), in the order of S1-12. logo_path and default_branch_id are set by
 * their own routes (the logo, S1-11). The two default taxes (PK-06) are an active tax of the company
 * or null (no tax proposed); SettingsService reads them again under its lock of the company row.
 */
final class SettingKeys
{
    /** What GET answers for a key the company has no row for. */
    public const DEFAULTS = ['fiscal_year_start_month' => 1, 'require_two_factor' => false];

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $tax = ['nullable', 'integer', TenantRules::exists('taxes')->where('is_active', true)];

        return [
            'company_address' => ['nullable', 'string', 'max:500'],
            'company_phone' => ['nullable', 'string', 'max:30'],
            'company_email' => ['nullable', 'string', 'email', 'max:191'],
            'invoice_footer' => ['nullable', 'string', 'max:500'],
            'default_sales_tax_id' => $tax,
            'default_purchase_tax_id' => $tax,
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
            'require_two_factor' => ['required', 'boolean'],
        ];
    }

    /** The keys that name a tax: SettingsService reads them again under its lock. */
    public const TAX_KEYS = ['default_sales_tax_id', 'default_purchase_tax_id'];

    /** A validated value as it is stored: the month and a tax id a number, the switch a boolean, the rest as given. */
    public static function cast(string $key, mixed $value): mixed
    {
        return match ($key) {
            'fiscal_year_start_month' => (int) $value,
            'require_two_factor' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            'default_sales_tax_id', 'default_purchase_tax_id' => $value === null ? null : (int) $value,
            default => $value,
        };
    }
}
