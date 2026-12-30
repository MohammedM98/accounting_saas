<?php

namespace App\Modules\Trade\Http\Requests;

use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Rules\InvoiceLines;
use App\Support\Exceptions\ApiException;
use App\Support\Rules\Amount;
use App\Support\Rules\TenantRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The invoice forms of S3-06, S3-08 and S3-11, for POST and PUT /api/v1/invoices. Only these fields reach
 * InvoiceService::saveDraft (SB-04): status, number and every total are the service's (V-23). The shape is
 * checked here: the type on POST only (a PUT keeps the draft's), Y-m-d dates, 1 to 249 items (V-20, decision
 * 152 (2)), the Amount rule on the quantity (decimal(18,4) like money) and each amount, the company's rows by
 * id, so another company's id does not exist (R-08). The line rules of ItemRules (V-20, V-21, R-05, V-04,
 * V-13, V-14) answer from the service on items.n.field, and the date's year and period (V-12, R-03) on invoice_date.
 * A return sends its original and a quantity per line of it (V-25, decision 159); any other field is not read, but a
 * partner or currency that is not the original's is refused. The original and its lines are the service's to find.
 */
final class SaveInvoiceRequest extends FormRequest
{
    /**
     * Before the rules, which need the company: the platform owner gets 403, not the 500 of MissingTenant. An
     * invoice that is no draft answers 409 document_not_draft before its body is read (V-24).
     */
    public function authorize(): bool
    {
        $user = $this->user();
        $invoice = $this->route('invoice');
        if (! ($user?->can('create', Invoice::class) ?? false)) {
            return false;
        }
        if ($invoice instanceof Invoice && $invoice->status !== InvoiceStatus::Draft) {
            throw new ApiException('document_not_draft', 409);
        }

        return ! $invoice instanceof Invoice || $user->can('update', $invoice);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $id = fn (string $table) => ['nullable', 'integer', 'bail', TenantRules::exists($table)];
        $invoice = $this->route('invoice');
        $type = $this->input('type');
        $kind = $invoice instanceof Invoice ? $invoice->type : InvoiceType::tryFrom(is_string($type) ? $type : '');
        $both = [
            ...($invoice === null ? ['type' => ['required', Rule::in(array_column(InvoiceType::cases(), 'value'))]] : []),
            'invoice_date' => ['required', 'date_format:Y-m-d'],
            'branch_id' => $id('branches'),
            'reference' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['present', new InvoiceLines],
            'items.*' => ['array'],
            'items.*.quantity' => ['required', new Amount],
        ];
        if ($kind?->isReturn()) {
            return [
                ...$both,
                'original_invoice_id' => [$invoice === null ? 'required' : 'nullable', 'integer'],
                'partner_id' => ['nullable', 'integer'],
                'currency_id' => ['nullable', 'integer'],
                'items.*.original_item_id' => ['required', 'integer'],
            ];
        }

        return [
            ...$both,
            'partner_id' => ['required', 'integer', 'bail', TenantRules::exists('partners')],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'currency_id' => ['required', 'integer', 'bail', TenantRules::exists('currencies')],
            // The rate's own checks (rate_required, rate_invalid, eight decimals) are ItemRules', which knows the base currency.
            'exchange_rate' => ['nullable', 'string'],
            'prices_include_tax' => ['nullable', 'boolean'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.account_id' => ['required', 'integer', 'bail', TenantRules::exists('accounts')],
            'items.*.cost_center_id' => $id('cost_centers'),
            'items.*.unit_price' => ['required', new Amount],
            'items.*.discount_amount' => ['nullable', new Amount],
            'items.*.tax_id' => $id('taxes'),
        ];
    }

    /** The type sent on POST; a PUT keeps its draft's (the type never changes after the first save, decision 152 (4)). */
    public function type(): string
    {
        $invoice = $this->route('invoice');

        return $invoice instanceof Invoice ? $invoice->type->value : (string) $this->validated('type');
    }

    /** @return array<string, mixed> */
    public function head(): array
    {
        return $this->safe()->only(['partner_id', 'invoice_date', 'due_date', 'branch_id', 'currency_id', 'exchange_rate',
            'prices_include_tax', 'reference', 'notes', 'original_invoice_id']);
    }

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = $this->validated('items');

        return $items;
    }
}
