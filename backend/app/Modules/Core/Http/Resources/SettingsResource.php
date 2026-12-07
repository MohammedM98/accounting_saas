<?php

namespace App\Modules\Core\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer of GET and PUT /api/v1/settings (S1-12 part 5): the company's fields, every setting key
 * of the screen (logo_url the path of the logo's route, never the stored file's path) and whether the
 * base currency is locked (V-09).
 */
final class SettingsResource extends JsonResource
{
    /** @param  array{company: array<string, mixed>, settings: array<string, mixed>, base_currency_locked: bool}  $resource */
    public function __construct(array $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var array{company: array<string, mixed>, settings: array<string, mixed>, base_currency_locked: bool} $settings */
        $settings = $this->resource;
        $company = $settings['company'];
        $values = $settings['settings'];

        return [
            'company' => [
                'name' => $company['name'],
                'legal_name' => $company['legal_name'],
                'tax_number' => $company['tax_number'],
                'country_code' => $company['country_code'],
                'base_currency_code' => $company['base_currency_code'],
                'timezone' => $company['timezone'],
                'locale' => $company['locale'],
            ],
            'settings' => [
                'company_address' => $values['company_address'],
                'company_phone' => $values['company_phone'],
                'company_email' => $values['company_email'],
                'logo_url' => $values['logo_url'],
                'invoice_footer' => $values['invoice_footer'],
                'default_sales_tax_id' => $values['default_sales_tax_id'],
                'default_purchase_tax_id' => $values['default_purchase_tax_id'],
                'default_branch_id' => $values['default_branch_id'],
                'fiscal_year_start_month' => $values['fiscal_year_start_month'],
                'require_two_factor' => $values['require_two_factor'],
            ],
            'base_currency_locked' => $settings['base_currency_locked'],
        ];
    }
}
