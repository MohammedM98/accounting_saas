<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Enums\CashAccountType;
use App\Modules\Trade\Models\CashAccount;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The dialog of S3-04, for a new cash account (POST) and an existing one (PUT). Only these fields
 * reach CashAccountService (SB-04): is_active has its own routes. The type, the currency and the
 * ledger account are required on create only: a PUT without them keeps the stored ones, and the
 * service refuses a change of any of them once the cash account is used (decision 142). The branch
 * and the currency are active ones of the company, or the cash account's own; the ledger account
 * exists in the company here, and V-19 is checked in CashAccountService under a lock of the account.
 * The four bank fields: the IBAN letters and digits up to 34; a cash box's are emptied by the service.
 */
final class SaveCashAccountRequest extends FormRequest
{
    /** Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. */
    public function authorize(): bool
    {
        return $this->user()?->can('manage', CashAccount::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $own = $this->route('cashAccount');
        $own = $own instanceof CashAccount ? $own : null;
        $onCreate = $own === null ? 'required' : 'sometimes';
        $activeOrOwn = fn (?int $id) => fn ($q) => $q->where(fn ($q) => $q->where('is_active', true)->when($id, fn ($q, int $id) => $q->orWhere('id', $id)));

        return [
            'type' => [$onCreate, Rule::enum(CashAccountType::class)],
            'name' => ['required', 'string', 'max:150'],
            'branch_id' => ['nullable', 'integer', 'bail', TenantRules::exists('branches')->where($activeOrOwn($own?->branch_id))],
            'currency_id' => [$onCreate, 'integer', 'bail', TenantRules::exists('currencies')->where($activeOrOwn($own?->currency_id))],
            'account_id' => [$onCreate, 'integer', 'bail', TenantRules::exists('accounts')],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_branch' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'iban' => ['nullable', 'string', 'max:34', 'regex:/^[A-Za-z0-9]+$/D'],
        ];
    }
}
