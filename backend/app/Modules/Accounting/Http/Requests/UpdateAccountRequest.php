<?php

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Models\Account;
use Illuminate\Foundation\Http\FormRequest;

/** The form of S2-02 for an existing account: the fields of a new one, its own code kept. */
final class UpdateAccountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Account::class) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $account = $this->route('account');

        return StoreAccountRequest::fields($account instanceof Account ? $account : null, $this->input('type'));
    }
}
