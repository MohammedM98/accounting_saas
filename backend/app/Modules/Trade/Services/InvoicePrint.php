<?php

namespace App\Modules\Trade\Services;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Trade\Enums\InvoiceStatus;
use App\Modules\Trade\Enums\InvoiceType;
use App\Modules\Trade\Models\Invoice;
use App\Modules\Trade\Models\InvoiceItem;
use App\Support\AmountInWords;
use App\Support\Export\Exporter;
use App\Support\Money;
use App\Support\TenantContext;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * An invoice or return in S3-09's print layout (print/invoice) as a PDF: the company's header from the settings, the title
 * of the kind, the party, the lines, the totals with the currency named once, the notes, the setting invoice_footer and
 * two signature lines. A sales invoice is «فاتورة ضريبية» only when the company has a tax number (owner's decision 41) and
 * alone prints its total in words; a sales return prints no tax number (docs/packages/PK-07.md section 7, point 16); a
 * draft is marked «مسودة — ليست فاتورة» on each of its pages. Amounts are the stored strings, shown with the
 * currency's places and never a digit less.
 */
final class InvoicePrint
{
    /** The most invoices one print holds (screens S3, point 11). */
    public const MAX_INVOICES = 50;

    /** The most lines one print holds, within the exporter's time limit and PHP's memory (decision 158). */
    public const MAX_LINES = 5000;

    public function __construct(private readonly TenantContext $context, private readonly Exporter $exporter) {}

    public function one(Invoice $invoice): Response
    {
        $document = $this->documents(new Collection([$invoice->id]))[0];

        return $this->pdf([$document], trim("{$document['title']} {$invoice->number}"));
    }

    /**
     * Each invoice once, in the order asked, one after another in one file. More than MAX_INVOICES ids, more
     * than MAX_LINES lines, or an id that is not one of the company's, is refused with validation_failed on filter.ids.
     *
     * @param  list<int>  $ids
     */
    public function many(array $ids): Response
    {
        $ids = (new Collection($ids))->unique()->values();
        if ($ids->count() > self::MAX_INVOICES) {
            throw self::refused('print_too_many', ['max' => self::MAX_INVOICES]);
        }

        return $this->pdf($this->documents($ids), (string) __('export.invoice.title', [], 'ar'));
    }

    /** @param  list<array<string, mixed>>  $documents */
    private function pdf(array $documents, string $name): Response
    {
        return $this->exporter->pdf('print.invoice', ['title' => $name, 'documents' => $documents], $name);
    }

    /**
     * The view's data of each invoice; every relation is read once for all of them.
     *
     * @param  Collection<int, int>  $ids
     * @return list<array<string, mixed>>
     */
    private function documents(Collection $ids): array
    {
        $invoices = Invoice::query()->whereKey($ids->all())->with(['partner', 'currency', 'originalInvoice', 'items'])->get()->keyBy('id');
        if ($invoices->count() !== $ids->count()) {
            throw self::refused('print_unknown');
        }
        if ($invoices->pluck('items')->flatten(1)->count() > self::MAX_LINES) {
            throw self::refused('print_too_many_lines', ['max' => self::MAX_LINES]);
        }
        $company = Tenant::query()->findOrFail($this->context->id(), ['id', 'legal_name', 'tax_number']);
        $settings = TenantSetting::values();
        $documents = [];
        foreach ($ids as $id) {
            $documents[] = self::document($invoices->get($id) ?? throw self::refused('print_unknown'), $company, $settings);
        }

        return $documents;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function document(Invoice $invoice, Tenant $company, array $settings): array
    {
        $draft = $invoice->status === InvoiceStatus::Draft;
        $sale = $invoice->type === InvoiceType::Sales;
        $taxNumbers = $invoice->type !== InvoiceType::SalesReturn;
        $customer = in_array($invoice->type, [InvoiceType::Sales, InvoiceType::SalesReturn], true);
        $text = fn (string $key) => (string) __("export.invoice.{$key}", [], 'ar');
        $money = fn (string $amount) => self::shown($amount, $invoice->currency->decimal_places);

        return [
            'title' => $text('titles.'.($sale && filled($company->tax_number) ? 'tax' : $invoice->type->value)),
            'draft' => $draft,
            // A line with no value is left out, never an empty label.
            'company' => array_filter(['legal_name' => $company->legal_name, 'tax_number' => $taxNumbers ? $company->tax_number : null,
                'address' => $settings['company_address'] ?? null, 'phone' => $settings['company_phone'] ?? null], filled(...)),
            'party' => array_filter([$customer ? 'customer' : 'supplier' => $invoice->partner->name,
                'tax_number' => $taxNumbers ? $invoice->partner->tax_number : null, 'address' => $invoice->partner->address], filled(...)),
            'info' => array_filter(['number' => $invoice->number, 'date' => $invoice->invoice_date->format('d/m/Y'),
                'due_date' => $invoice->due_date?->format('d/m/Y'), 'original' => $invoice->originalInvoice?->number,
                match ($invoice->type) {
                    InvoiceType::Purchase => 'supplier_invoice', InvoiceType::PurchaseReturn => 'supplier_note', default => 'reference'
                } => $invoice->reference,
                'currency' => "{$invoice->currency->name_ar} ({$invoice->currency->code})"], filled(...)),
            'long' => $invoice->items->contains(fn (InvoiceItem $item) => max(strlen($item->unit_price), strlen($item->line_subtotal), strlen($item->line_total)) > 14),
            'inclusive' => $invoice->prices_include_tax,
            'lines' => $invoice->items->map(fn (InvoiceItem $item) => ['no' => $item->line_no, 'description' => $item->description,
                'quantity' => self::shown($item->quantity, 0), 'unit_price' => $money($item->unit_price), 'discount' => $money($item->discount_amount),
                'tax_rate' => self::shown($item->tax_rate, 0).'%', 'net' => $money($item->line_subtotal), 'tax' => $money($item->tax_amount),
                'total' => $money($item->line_total)])->all(),
            'totals' => ['discount' => $money($invoice->discount_total), 'subtotal' => $money($invoice->subtotal), 'tax' => $money($invoice->tax_total),
                'total' => $money($invoice->total)],
            'words' => $sale && ! $draft ? AmountInWords::ar($invoice->total, $invoice->currency->code) : null,
            'notes' => $invoice->notes,
            'footer' => $settings['invoice_footer'] ?? null,
        ];
    }

    /** An amount as it is read: thousands grouped, at least $places decimals, and any further digit that is not a trailing zero. */
    private static function shown(string $amount, int $places): string
    {
        [$units, $decimals] = explode('.', Money::format($amount));
        $decimals = str_pad(rtrim($decimals, '0'), $places, '0');

        return preg_replace('/\B(?=(\d{3})+$)/', ',', $units).($decimals === '' ? '' : ".{$decimals}");
    }

    /** @param  array<string, int>  $with */
    private static function refused(string $key, array $with = []): ValidationException
    {
        return ValidationException::withMessages(['filter.ids' => __("export.invoices.{$key}", $with, 'ar')]);
    }
}
