{{-- The head of a printed document: the company, the document's title, the logo and the date of printing (print.layout; print.invoice repeats it for each invoice). --}}
<header>
    <div>
        <div class="company">{{ $company }}</div>
        <h1>{{ $title }}</h1>
    </div>
    <div class="side">
        @if ($logo)
            <img src="{{ $logo }}" alt="">
        @endif
        <div>{{ __('export.printed_at') }} <span class="ltr">{{ $printedAt }}</span></div>
    </div>
</header>
