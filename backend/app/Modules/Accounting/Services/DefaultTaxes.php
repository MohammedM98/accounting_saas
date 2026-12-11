<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;

/**
 * A part of config/registration.php, after ChartOfAccounts (database section 7): a new company's tax
 * VAT16 at 16% on the system accounts vat_output and vat_input, made the default of sales and of
 * purchases, each written through the model, so each writes its audit row (R-11). A default that is
 * already set is never overwritten, so PK-06-P2-01's data migration runs this for the companies that
 * existed before PK-06 too.
 */
final class DefaultTaxes
{
    public const KEYS = ['default_sales_tax_id', 'default_purchase_tax_id'];

    public function __invoke(Tenant $tenant, User $owner): void
    {
        $tax = Tax::create([
            'code' => 'VAT16',
            'name' => 'ضريبة القيمة المضافة 16%',
            'rate' => '16.0000',
            'sales_account_id' => Account::where('system_key', 'vat_output')->sole()->id,
            'purchase_account_id' => Account::where('system_key', 'vat_input')->sole()->id,
        ]);

        foreach (self::KEYS as $key) {
            $setting = TenantSetting::where('key', $key)->first() ?? new TenantSetting(['key' => $key]);
            if ($setting->value === null) {
                $setting->fill(['value' => $tax->id])->save();
            }
        }
    }
}
