<?php

namespace App\Modules\Core\Http\Requests;

use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Settings\SettingKeys;
use App\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PUT /api/v1/settings (S1-12): any of the company's own fields and any key of SettingKeys, each by
 * its rule. A field it does not accept is refused on that field, never dropped in silence
 * (decision 69): the read-only country, time zone and language, the logo and the default branch
 * (their own routes), and the tax keys until PK-06. Turning require_two_factor on needs the user's
 * own two-factor first (decision 70).
 */
final class UpdateSettingsRequest extends FormRequest
{
    /** The company fields that may change here (Tenant's fillable ones). */
    private const COMPANY = ['name', 'legal_name', 'tax_number', 'base_currency_code'];

    public function authorize(): bool
    {
        return $this->user()?->can('manage', TenantSetting::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'company' => ['sometimes', 'array'],
            'company.name' => ['sometimes', 'required', 'string', 'max:150'],
            'company.legal_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'company.tax_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            // One of the company's active currencies (S1-12 part 2); V-09's lock is the service's.
            'company.base_currency_code' => ['sometimes', 'required', 'string',
                Rule::exists('currencies', 'code')->where('tenant_id', app(TenantContext::class)->id())->where('is_active', true)],
            'settings' => ['sometimes', 'array'],
        ];
        foreach (SettingKeys::rules() as $key => $keyRules) {
            $rules["settings.{$key}"] = ['sometimes', ...$keyRules];
        }

        return $rules;
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (['company' => self::COMPANY, 'settings' => array_keys(SettingKeys::rules())] as $group => $accepted) {
                $given = $this->input($group);
                foreach (is_array($given) ? array_diff(array_keys($given), $accepted) : [] as $field) {
                    $validator->errors()->add("{$group}.{$field}", __('errors.field_not_accepted', [], 'ar'));
                }
            }
            // Decision 70: SB-07 would shut the user saving it out of this very screen.
            if ($this->boolean('settings.require_two_factor') && $this->user()?->two_factor_confirmed_at === null) {
                $validator->errors()->add('settings.require_two_factor', __('errors.two_factor_first', [], 'ar'));
            }
        }];
    }
}
