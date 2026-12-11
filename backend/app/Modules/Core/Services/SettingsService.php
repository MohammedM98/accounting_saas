<?php

namespace App\Modules\Core\Services;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Accounting\Models\Tax;
use App\Modules\Accounting\Services\ExchangeRateService;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Settings\SettingKeys;
use App\Support\BaseCurrencyLock;
use App\Support\Exceptions\ApiException;
use App\Support\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The company settings of S1-12: the company's own fields on tenants and the keys of
 * tenant_settings. Each write goes through the model, so the audit log gets one row on tenants for
 * the changed company fields, one per changed setting key, and one per currency whose is_base
 * moves (R-11); a value equal to the stored one writes nothing (decision 69).
 */
final class SettingsService
{
    /** The path of GET /api/v1/settings/logo: the logo is never served from a public or signed URL (screens S1, point 19). */
    public const LOGO_URL = '/api/v1/settings/logo';

    public function __construct(private readonly TenantContext $context, private readonly BaseCurrencyLock $lock,
        private readonly ExchangeRateService $rates) {}

    /** @return array{company: array<string, mixed>, settings: array<string, mixed>, base_currency_locked: bool} */
    public function read(): array
    {
        $tenant = Tenant::query()->findOrFail($this->context->id());
        $values = TenantSetting::values() + SettingKeys::DEFAULTS;

        return [
            'company' => $tenant->only(['name', 'legal_name', 'tax_number', 'country_code', 'base_currency_code', 'timezone', 'locale']),
            'settings' => [
                'company_address' => $values['company_address'] ?? null,
                'company_phone' => $values['company_phone'] ?? null,
                'company_email' => $values['company_email'] ?? null,
                'logo_url' => isset($values['logo_path']) ? self::LOGO_URL : null,
                'invoice_footer' => $values['invoice_footer'] ?? null,
                'default_sales_tax_id' => $values['default_sales_tax_id'] ?? null,
                'default_purchase_tax_id' => $values['default_purchase_tax_id'] ?? null,
                'default_branch_id' => $values['default_branch_id'] ?? null,
                'fiscal_year_start_month' => $values['fiscal_year_start_month'],
                'require_two_factor' => $values['require_two_factor'],
            ],
            'base_currency_locked' => $this->lock->locked(),
        ];
    }

    /**
     * @param  array{company?: array<string, mixed>, settings?: array<string, mixed>}  $data  validated by UpdateSettingsRequest
     * @return array{company: array<string, mixed>, settings: array<string, mixed>, base_currency_locked: bool}
     */
    public function update(array $data): array
    {
        DB::transaction(function () use ($data): void {
            // One save of the settings at a time per company: the first save of a key creates its row.
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($this->context->id());
            $company = $data['company'] ?? [];
            $base = $company['base_currency_code'] ?? $tenant->base_currency_code;
            if ($base !== $tenant->base_currency_code) {
                $this->lock->assertOpen();
                $this->moveBaseCurrency((string) $base);
            }
            $tenant->update($company);

            $settings = $data['settings'] ?? [];
            $this->assertTaxes($settings);
            $rows = TenantSetting::query()->get()->keyBy('key');
            foreach (array_keys(SettingKeys::rules()) as $key) {
                if (! array_key_exists($key, $settings)) {
                    continue;
                }
                $value = SettingKeys::cast($key, $settings[$key]);
                $row = $rows->get($key);
                if ($row instanceof TenantSetting) {
                    $row->update(['value' => $value]);
                } elseif ($value !== null) {
                    TenantSetting::create(['key' => $key, 'value' => $value]);
                }
            }
        });

        return $this->read();
    }

    /**
     * The default taxes read again under the company's lock: the Form Request checked them before it,
     * and a switch-off of a tax (TaxService, under the same row FOR SHARE) may have landed since.
     *
     * @param  array<string, mixed>  $settings
     */
    private function assertTaxes(array $settings): void
    {
        foreach (SettingKeys::TAX_KEYS as $key) {
            $id = $settings[$key] ?? null;
            if ($id !== null && ! Tax::query()->whereKey($id)->where('is_active', true)->sharedLock()->exists()) {
                throw new ApiException('validation_failed', 422, ["settings.{$key}" => [__('validation.exists', ['attribute' => "settings.{$key}"])]]);
            }
        }
    }

    /**
     * currencies.is_base follows tenants.base_currency_code: the company's currencies locked, the old
     * base cleared before the new one is set (one base_marker per company). A currency with stored
     * rates cannot become the base (V-08: ExchangeRateService::assertNoneFor, under the same lock).
     */
    private function moveBaseCurrency(string $code): void
    {
        $currencies = Currency::query()->lockForUpdate()->get();
        $new = $currencies->first(fn (Currency $currency) => $currency->code === $code && $currency->is_active)
            ?? throw new ApiException('validation_failed', 422, ['company.base_currency_code' => [__('errors.validation_failed', [], 'ar')]]);
        $this->rates->assertNoneFor($new);
        $currencies->first(fn (Currency $currency) => $currency->is_base)?->update(['is_base' => false]);
        $new->update(['is_base' => true]);
    }
}
