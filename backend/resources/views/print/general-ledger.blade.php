{{--
    The general ledger of S2-09 as its print and PDF (screens S2, S2-09 part 1, point 10): the bar's
    choices in words, the account strip with its four figures and sides, then every line of the range
    between the opening row and the closing row, each with its running balance. The frame adds the
    company, the logo and the page numbers. Every figure is GeneralLedgerQuery's, nothing summed here.
--}}
@use(App\Support\Export\PrintText)
@extends('print.layout')

@php
    $meta = $page->meta;
    $date = fn (string $day) => \Carbon\CarbonImmutable::createFromFormat('!Y-m-d', $day)->format('d/m/Y');
    $side = fn (?string $side) => $side === null ? '' : __("export.general_ledger.sides.{$side}");
    $empty = true;
@endphp

@section('styles')
    .choices { margin: -2mm 0 4mm; color: #5c6670; font-size: 8pt; }
    .strip { display: grid; grid-template-columns: 2fr repeat(4, 1fr); gap: 1.5mm 6mm; margin-bottom: 4mm; }
    .strip div { display: flex; flex-direction: column; align-items: flex-start; }
    .strip span:first-child { color: #5c6670; font-size: 8pt; }
    .strip div:not(:first-child) span:last-child { white-space: nowrap; }
    td.num { white-space: nowrap; }
    .num { text-align: end; }
    .lines td, .lines th { font-size: 8pt; }
    .lines td.ltr { white-space: nowrap; } /* a date or an entry number never breaks */
    .edge td { font-weight: 600; background: #f6f8f8; }
@endsection

@section('content')
    <p class="choices">
        {{ __('export.general_ledger.choices', ['from' => $date($filters['date_from']), 'to' => $date($filters['date_to']),
            'branch' => $names['branch'] ?? __('export.general_ledger.all_branches'), 'currency' => $meta['currency_code']]) }}{{ $names['cost_center'] === null ? '' : '، '.__('export.general_ledger.cost_center', ['name' => $names['cost_center']]) }}{{
            $names['partner'] === null ? '' : '، '.__('export.general_ledger.partner', ['name' => $names['partner']]) }}
    </p>
    <div class="strip">
        <div>
            <span>{{ __('export.general_ledger.account') }}</span>
            <span><span class="ltr">{{ $meta['account']['code'] }}</span> {{ $meta['account']['name_ar'] }} · {{ __("export.accounts.types.{$meta['account']['type']}") }}</span>
        </div>
        @foreach (['opening' => [$meta['opening_balance'], $side($meta['opening_side'])], 'debit' => [$meta['period_debit'], ''],
            'credit' => [$meta['period_credit'], ''], 'closing' => [$meta['closing_balance'], $side($meta['closing_side'])]] as $key => [$amount, $words])
            <div>
                <span>{{ __("export.general_ledger.strip.{$key}") }}</span>
                <span><span class="ltr">{{ $amount }}</span> {{ $words }} <span class="ltr">{{ $meta['currency_code'] }}</span></span>
            </div>
        @endforeach
    </div>
    <table class="lines dense">
        <thead>
            <tr>
                @foreach (__('export.general_ledger.headers') as $header)
                    <th @class(['num' => in_array($loop->index, [5, 6, 7], true)])>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            <tr class="edge">
                <td class="ltr">{{ $date($filters['date_from']) }}</td>
                <td colspan="6">{{ __('export.general_ledger.opening') }}</td>
                <td class="num"><span class="ltr">{{ $meta['opening_balance'] }}</span></td>
                <td>{{ $side($meta['opening_side']) }}</td>
            </tr>
            @foreach ($page as $line)
                @php($empty = false)
                <tr>
                    <td class="ltr">{{ $date($line['entry_date']) }}</td>
                    <td class="ltr">{{ $line['number'] }}</td>
                    <td>{{ PrintText::whole($line['description']) }}</td>
                    <td>{{ $line['partner']['name'] ?? '' }}</td>
                    <td>{{ $line['cost_center']['name'] ?? '' }}</td>
                    <td class="num"><span class="ltr">{{ $line['base_debit'] }}</span></td>
                    <td class="num"><span class="ltr">{{ $line['base_credit'] }}</span></td>
                    <td class="num"><span class="ltr">{{ $line['balance'] }}</span></td>
                    <td>{{ $side($line['balance_side']) }}</td>
                </tr>
            @endforeach
            <tr class="edge">
                <td class="ltr">{{ $date($filters['date_to']) }}</td>
                <td colspan="4">{{ __('export.general_ledger.closing') }}</td>
                <td class="num"><span class="ltr">{{ $meta['period_debit'] }}</span></td>
                <td class="num"><span class="ltr">{{ $meta['period_credit'] }}</span></td>
                <td class="num"><span class="ltr">{{ $meta['closing_balance'] }}</span></td>
                <td>{{ $side($meta['closing_side']) }}</td>
            </tr>
        </tbody>
    </table>
    @if ($empty)
        <p class="empty">{{ __('export.general_ledger.no_lines') }}</p>
    @endif
@endsection
