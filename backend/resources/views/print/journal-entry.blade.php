{{--
    One journal entry as S2-07's print layout (screens S2, S2-07 part 1): the company's legal name and
    tax number under the frame's header, the number, status and information, the lines, the totals,
    three signature lines; the frame adds the company, logo and page numbers. A draft has no number
    and carries the watermark «مسودة» on every page. Every amount is the API's string, nothing summed here.
--}}
@use(App\Support\Export\PrintText)
@extends('print.layout')

@section('styles')
    @if ($partners)
        @page { size: A4 landscape; } /* eleven columns: upright, names and headings broke word by word */
    @endif
    .company-ids { display: flex; gap: 8mm; margin: -3mm 0 4mm; color: #5c6670; font-size: 8pt; }
    .head { display: flex; gap: 8mm; align-items: baseline; margin-bottom: 3mm; font-size: 11pt; font-weight: 600; }
    .info { display: grid; grid-template-columns: repeat(4, 1fr); gap: 1.5mm 6mm; margin-bottom: 4mm; }
    .info div, .description { display: flex; flex-direction: column; align-items: flex-start; }
    .info span:first-child, .description span:first-child { color: #5c6670; font-size: 8pt; }
    .description { margin-bottom: 3mm; }
    .info + table { margin-top: 2mm; }
    td.num { white-space: nowrap; }
    .num { text-align: end; }
    .lines td, .lines th { font-size: 8pt; }
    tfoot { display: table-row-group; } /* the grand total once, after the last line, not repeated under every page */
    tfoot td { font-weight: 600; border-top: 0.75pt solid #9aa5ad; border-bottom: none; }
    .signatures { display: flex; gap: 10mm; margin-top: 16mm; break-inside: avoid; }
    .signatures div { flex: 1; padding-top: 2mm; border-top: 0.5pt solid #1b1f23; text-align: center; }
    .watermark { position: fixed; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none;
        font-size: 96pt; font-weight: 600; color: rgba(27, 31, 35, 0.08); transform: rotate(-30deg); z-index: -1; }
@endsection

@section('content')
    @if ($draft)
        <div class="watermark">{{ __('export.journal_entries.statuses.draft') }}</div>
    @endif
    @if ($legalName || $taxNumber)
        <div class="company-ids">
            @if ($legalName)
                <span>{{ __('export.journal_entry.legal_name') }}: {{ $legalName }}</span>
            @endif
            @if ($taxNumber)
                <span>{{ __('export.journal_entry.tax_number') }}: <span class="ltr">{{ $taxNumber }}</span></span>
            @endif
        </div>
    @endif
    <div class="head">
        @unless ($draft)
            <span>{{ __('export.journal_entry.number') }}: <span class="ltr">{{ $number }}</span></span>
        @endunless
        <span>{{ __('export.journal_entry.status') }}: {{ $status }}</span>
    </div>
    {{-- S2-07 part 3: date to reference, the description across the width, then who created and posted it. --}}
    @foreach ([$info, null, $authors] as $block)
        @if ($block === null)
            <div class="description"><span>{{ __('export.journal_entry.description') }}</span><span>{{ PrintText::whole($description) }}</span></div>
        @else
            <div class="info">
                @foreach ($block as $key => $value)
                    <div><span>{{ __("export.journal_entry.info.{$key}") }}</span><span @class(['ltr' => in_array($key, ['date', 'reference', 'created_at', 'posted_at'], true)])>{{ $value === '' ? '—' : PrintText::whole($value) }}</span></div>
                @endforeach
            </div>
        @endif
    @endforeach
    <table class="lines dense">
        <thead>
            <tr>
                @foreach (__('export.journal_entry.headers') as $header)
                    @continue($loop->index === 2 && ! $partners)
                    <th @class(['num' => $loop->index >= 6])>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td class="ltr">{{ $line['no'] }}</td>
                    <td><span class="ltr">{{ $line['code'] }}</span> {{ $line['account'] }}</td>
                    @if ($partners)
                        <td>{{ $line['partner'] }}</td>
                    @endif
                    <td>{{ $line['cost_center'] }}</td>
                    <td>{{ PrintText::whole($line['description']) }}</td>
                    <td class="ltr">{{ $line['currency'] }}</td>
                    <td class="num"><span class="ltr">{{ $line['rate'] }}</span></td>
                    <td class="num"><span class="ltr">{{ $line['debit'] }}</span></td>
                    <td class="num"><span class="ltr">{{ $line['credit'] }}</span></td>
                    <td class="num"><span class="ltr">{{ $line['base_debit'] }}</span></td>
                    <td class="num"><span class="ltr">{{ $line['base_credit'] }}</span></td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="{{ $partners ? 9 : 8 }}">{{ __('export.journal_entry.totals') }}</td>
                <td class="num"><span class="ltr">{{ $totalDebit }}</span></td>
                <td class="num"><span class="ltr">{{ $totalCredit }}</span></td>
            </tr>
        </tfoot>
    </table>
    @if ($lines === [])
        <p class="empty">{{ __('export.journal_entry.no_lines') }}</p>
    @endif
    <div class="signatures">
        @foreach (__('export.journal_entry.signatures') as $signature)
            <div>{{ $signature }}</div>
        @endforeach
    </div>
@endsection
