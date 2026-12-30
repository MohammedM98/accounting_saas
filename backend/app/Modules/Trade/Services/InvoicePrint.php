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
 * draft is marked «مسودة — ليست فاتورة» on each of its pages. The foot of every page holds the number, which a draft has not, and
 * the page of the document's own pages (decision 164). Amounts are the stored strings, shown with the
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

    /**
     * The file of $documents, each counting its own pages (decision 164). Chromium's total is the whole file's, so the pages
     * of each document are known only from a first print: several documents, one of them longer than a page, print twice.
     *
     * @param  list<array<string, mixed>>  $documents
     */
    private function pdf(array $documents, string $name): Response
    {
        $print = fn (array $pages) => $this->exporter->pdf('print.invoice', ['title' => $name, 'documents' => $documents, 'pages' => $pages], $name);
        $one = array_fill(0, count($documents), 1);
        $file = $print($one);
        if (count($documents) === 1) {
            return $file; // the view takes Chromium's own total
        }
        $pages = self::pages((string) $file->getContent(), count($documents));

        return $pages === $one ? $file : $print($pages);
    }

    /**
     * The pages of each of the $count documents of $pdf: Chromium names the page each document starts on, as the target of
     * the view's links to it, and numbers the pages' objects in their order. All null when the file does not say so.
     *
     * @return list<int|null>
     */
    private static function pages(string $pdf, int $count): array
    {
        preg_match_all('/(\d+) 0 obj\s*<<\/Type \/Page\b/', $pdf, $found);
        $objects = array_map(intval(...), $found[1]);
        sort($objects);
        preg_match_all('/\/invoice-(\d+) \[(\d+) 0 R/', $pdf, $found);
        $starts = array_map(fn (string $object) => array_search((int) $object, $objects, true), array_combine($found[1], $found[2]));
        ksort($starts);
        if (count($starts) !== $count || in_array(false, $starts, true)) {
            return array_fill(0, $count, null);
        }
        $ends = [...array_slice($starts, 1), count($objects)];

        return array_map(fn (int $start, int $end) => $end - $start, array_values($starts), $ends);
    }

    /**
     * $text as the inside of a CSS string: every character but an ASCII letter, digit or hyphen is escaped, since a number holds
     * the fiscal year's name, which a user writes.
     */
    private static function css(string $text): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9-]/u', fn (array $char) => sprintf('\\%06X', mb_ord($char[0])), $text);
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
            // Isolated left to right, as the head shows it: an Arabic year's name would turn its parts around.
            'foot' => $invoice->number === null ? null : self::css("\u{2066}{$invoice->number}\u{2069}"),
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
