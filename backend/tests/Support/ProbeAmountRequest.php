<?php

namespace Tests\Support;

use App\Support\Rules\Amount;
use Illuminate\Foundation\Http\FormRequest;

/** The Form Request of TestRoutes: one amount under the Amount rule (R-09). */
final class ProbeAmountRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['amount' => ['required', new Amount]];
    }
}
