{{-- The chart of accounts of S2-01 as a PDF: every row in tree order, each name set in by its level. --}}
@extends('print.layout')

@section('styles')
    .group td { font-weight: 600; }
    .code { white-space: nowrap; }
    .name { width: 35%; }
@endsection

@section('content')
    <table>
        <thead>
            <tr>
                @foreach ($headers as $header)
                    <th @class(['name' => $loop->index === 1])>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr @class(['group' => $row['group']])>
                    <td class="code"><span class="ltr">{{ $row['cells'][0] }}</span></td>
                    <td class="name" style="padding-inline-start: {{ 2 + 4 * (min($row['level'], 10) - 1) }}mm">{{ $row['cells'][1] }}</td>
                    @foreach (array_slice($row['cells'], 2) as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($rows === [])
        <p class="empty">{{ __('export.empty') }}</p>
    @endif
@endsection
