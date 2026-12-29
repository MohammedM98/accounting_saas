{{-- The head of a printed document: the company, the document's title, the logo and the date of printing (print.layout, whose styles hold the logo once; print.invoice repeats it for each invoice). --}}
<header>
    <div>
        <div class="company">{{ $company }}</div>
        <h1>{{ $title }}</h1>
    </div>
    <div class="side">
        @if ($logo)
            <img class="logo" alt="">
        @endif
        <div>{{ __('export.printed_at') }} <span class="ltr">{{ $printedAt }}</span></div>
    </div>
</header>
