<?php

namespace Tests\Arch\fixtures\input\Modules\Trade\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreInvoiceRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['partner_id' => ['required']];
    }
}
