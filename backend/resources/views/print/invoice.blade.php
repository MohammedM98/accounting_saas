{{--
    Invoices and returns as S3-09's print layout (screens S3, S3-09 part 1), each on its own pages under its own header:
    the company, the party, the lines, the totals, the words of a sales total, the notes, the footer and the
    signatures. Each document has a page name of its own: its margins hold its number and the page of its own pages, counted by
    a counter of that name (decision 164), and the mark of a draft. The number in the style block is escaped for CSS by
    PrintText::foot. A document's empty link to itself makes Chromium name in the file the page the document starts on.
    Nothing is calculated here.
--}}
@use(App\Support\Export\PrintText)
@extends('print.layout')

@section('styles')
    @foreach ($documents as $document)
        @page invoice-{{ $loop->index }} {
            counter-increment: page invoice-{{ $loop->index }};
            @bottom-center {
                content: @if ($document['foot'] !== null) "{{ $document['foot'] }}" " · " @endif "{{ __('export.page') }} " counter(invoice-{{ $loop->index }})
                    @if ($loop->count === 1) " {{ __('export.of') }} " counter(pages) @elseif ($pages[$loop->index]) " {{ __('export.of') }} {{ $pages[$loop->index] }}" @endif;
            }
            @if ($document['draft'])
                @top-center { content: "{{ __('export.invoice.draft') }}"; font-family: 'IBM Plex Sans Arabic', sans-serif; font-size: 15pt; font-weight: 600; color: #b3261e; }
            @endif
        }
    @endforeach
    .invoice + .invoice { break-before: page; }
    .ids { display: flex; flex-wrap: wrap; gap: 1mm 8mm; margin: -3mm 0 5mm; color: #5c6670; font-size: 8pt; }
    .head { display: grid; grid-template-columns: 1fr 1fr; gap: 10mm; margin-bottom: 5mm; }
    .head dl { display: grid; grid-template-columns: auto 1fr; gap: 1mm 4mm; margin: 0; align-content: start; }
    dt { color: #5c6670; }
    dd { margin: 0; overflow-wrap: anywhere; }
    .head dl dd:nth-of-type(1) { font-weight: 600; }
    .num { text-align: end; white-space: nowrap; }
    .lines th { font-size: 8pt; }
    .lines td { font-size: 8.5pt; }
    .lines td:nth-child(2) { width: 34%; overflow-wrap: anywhere; }
    /* Amounts of ten digits and more: smaller, then broken before they could leave the page. */
    .long th, .long td { padding-inline: 1mm; font-size: 6.5pt; }
    .long td:nth-child(2) { width: 20%; }
    .long .num { white-space: normal; overflow-wrap: anywhere; }
    .close { break-inside: avoid; }
    .totals { width: 82mm; margin: 4mm 0 0; margin-inline-start: auto; }
    .totals tr:last-child td { font-size: 11pt; font-weight: 600; border-top: 0.75pt solid #1a7569; border-bottom: none; }
    .words { margin: 2mm 0 0; font-weight: 600; text-align: end; }
    .text { margin: 5mm 0 0; white-space: pre-line; overflow-wrap: anywhere; }
    .text b { display: block; font-weight: 400; color: #5c6670; font-size: 8pt; }
    .signatures { display: flex; gap: 20mm; margin-top: 18mm; }
    .signatures div { flex: 1; padding-top: 2mm; border-top: 0.5pt solid #1b1f23; text-align: center; }
    .footer { margin-top: 8mm; text-align: center; color: #5c6670; }
@endsection

@section('header', '')

@section('content')
    @foreach ($documents as $document)
        <section class="invoice" id="invoice-{{ $loop->index }}" style="page: invoice-{{ $loop->index }}">
            <a href="#invoice-{{ $loop->index }}"></a>
            @include('print.header', ['title' => $document['title']])
            <div class="ids">
                @foreach ($document['company'] as $key => $value)
                    <span>{{ __("export.invoice.company.{$key}") }}: <span @class(['ltr' => in_array($key, ['tax_number', 'phone'], true)])>{{ $value }}</span></span>
                @endforeach
            </div>
            <div class="head">
                @foreach (['party', 'info'] as $block)
                    <dl>
                        @foreach ($document[$block] as $key => $value)
                            <dt>{{ __("export.invoice.{$block}.{$key}") }}</dt>
                            <dd><span @class(['ltr' => in_array($key, ['tax_number', 'number', 'date', 'due_date', 'original', 'reference', 'supplier_invoice', 'supplier_note'], true)])>{{ PrintText::whole($value) }}</span></dd>
                        @endforeach
                    </dl>
                @endforeach
            </div>
            <table @class(['lines', 'long' => $document['long']])>
                <thead>
                    <tr>
                        @foreach (__('export.invoice.headers') as $key => $header)
                            <th @class(['num' => $loop->index >= 2])>{{ $key === 'unit_price' && $document['inclusive'] ? __('export.invoice.unit_price_inclusive') : $header }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($document['lines'] as $line)
                        <tr>
                            @foreach ($line as $key => $value)
                                <td @class(['num' => $loop->index >= 2])><span @class(['ltr' => $key !== 'description'])>{{ $key === 'description' ? PrintText::whole($value) : $value }}</span></td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @if ($document['lines'] === [])
                <p class="empty">{{ __('export.invoice.no_lines') }}</p>
            @endif
            <div class="close">
                <table class="totals">
                    @foreach ($document['totals'] as $key => $value)
                        <tr><td>{{ __("export.invoice.totals.{$key}") }}</td><td class="num"><span class="ltr">{{ $value }}</span></td></tr>
                    @endforeach
                </table>
                @if ($document['words'])
                    <p class="words">{{ $document['words'] }}</p>
                @endif
            </div>
            @if ($document['notes'])
                <div class="text"><b>{{ __('export.invoice.notes') }}</b>{{ PrintText::whole($document['notes']) }}</div>
            @endif
            <div class="close">
                <div class="signatures">
                    @foreach (__('export.invoice.signatures') as $signature)
                        <div>{{ $signature }}</div>
                    @endforeach
                </div>
                @if ($document['footer'])
                    <div class="text footer">{{ $document['footer'] }}</div>
                @endif
            </div>
        </section>
    @endforeach
@endsection
