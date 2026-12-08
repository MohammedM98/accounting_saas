<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\NormalBalance;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Rules\AccountCodeFree;
use App\Modules\Accounting\Rules\AccountCurrency;
use App\Modules\Accounting\Rules\AccountParent;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The form of S2-02 for a new account. Only these fields reach AccountService (SB-04): level is set
 * by the service from the tree, system_key only by the seeded chart, is_active by its own routes.
 * V-01 on code, V-02 on parent_id (a group of the company of the type sent), V-03's Form Request
 * part on currency_id; an id of another company does not exist here (R-08).
 */
final class StoreAccountRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Account::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fields(null, $this->input('type'));
    }

    /**
     * The fields of S2-02; $account is the account being edited, whose own code is no clash.
     *
     * @return array<string, mixed>
     */
    public static function fields(?Account $account, mixed $type): array
    {
        return [
            'parent_id' => ['nullable', 'integer', 'bail', TenantRules::exists('accounts'), new AccountParent($type)],
            'code' => ['bail', 'required', 'string', 'max:20', new AccountCodeFree($account?->id)],
            'name_ar' => ['required', 'string', 'max:150'],
            'name_en' => ['nullable', 'string', 'max:150'],
            'type' => ['required', Rule::enum(AccountType::class)],
            'normal_balance' => ['required', Rule::enum(NormalBalance::class)],
            'is_group' => ['sometimes', 'boolean'],
            // An active currency (the picker of S2-02), or the one the account already has, which may since be switched off.
            'currency_id' => ['nullable', 'integer', 'bail', TenantRules::exists('currencies')->where(fn ($currencies) => $currencies->where(fn ($usable) => $usable
                ->where('is_active', true)->when($account?->currency_id, fn ($kept, int $id) => $kept->orWhere('id', $id)))), new AccountCurrency($type)],
        ];
    }
}
