{{--
    The frame of every PDF of Exporter (docs/packages/PK-04.md section 1, decision 80): the company's
    name and logo, the title, the date of printing and the page numbers, right to left. A print view
    extends it and fills "content" (and "styles" for its own rules; one of several documents empties
    "header" and gives each its own). The page loads nothing from
    outside and runs no script: the policy below allows only the embedded fonts and logo, and the
    inline styles. Every value is escaped by {{ }}; no value of a user goes into the style block:
    the logo there is the server's own base64 of a checked image, written once however many headers a file has.
    The one exception, the document's number at the foot of its pages (decision 164: $foot, or print.invoice's own),
    is escaped for CSS by PrintText::foot; a report and a draft have none. PrintText::whole keeps the numbers
    inside a text on one line.
--}}
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; font-src data:; img-src data:; base-uri 'none'; form-action 'none'">
    <title>{{ $title }}</title>
    <style>
        @foreach ($fonts as $font)
        @font-face { font-family: 'IBM Plex Sans Arabic'; font-style: normal; font-weight: {{ $font['weight'] }}; src: url(data:font/woff2;base64,{{ $font['data'] }}) format('woff2'); unicode-range: {{ $font['range'] }}; }
        @endforeach
        @page {
            size: A4;
            margin: 16mm 14mm 18mm;
            @bottom-center {
                content: @isset($foot) "{{ $foot }}" " · " @endisset "{{ __('export.page') }} " counter(page) " {{ __('export.of') }} " counter(pages);
                font-family: 'IBM Plex Sans Arabic', sans-serif;
                font-size: 8pt;
                color: #5c6670;
            }
        }
        html { font-family: 'IBM Plex Sans Arabic', sans-serif; font-size: 9pt; line-height: 1.5; color: #1b1f23; }
        body { margin: 0; }
        header { display: flex; align-items: center; justify-content: space-between; gap: 6mm; padding-bottom: 3mm; margin-bottom: 5mm; border-bottom: 0.75pt solid #1a7569; }
        header .company { font-weight: 600; font-size: 10pt; }
        header h1 { margin: 1mm 0 0; font-size: 14pt; font-weight: 600; }
        header .side { display: flex; flex-direction: column; align-items: flex-end; gap: 1mm; color: #5c6670; font-size: 8pt; }
        header img { max-height: 16mm; max-width: 45mm; object-fit: contain; }
        @if ($logo)
        header .logo { content: url({{ $logo }}); }
        @endif
        table { width: 100%; border-collapse: collapse; }
        thead { display: table-header-group; }
        tr { break-inside: avoid; }
        th, td { padding: 1.2mm 2mm; text-align: start; vertical-align: top; border-bottom: 0.5pt solid #d9dde1; }
        th { font-weight: 600; background: #eef2f2; border-bottom-color: #9aa5ad; }
        .ltr { direction: ltr; unicode-bidi: isolate; font-variant-numeric: tabular-nums; }
        .number { white-space: nowrap; }
        .long-number { display: inline-block; max-width: 100%; white-space: normal; overflow-wrap: anywhere; }
        /* The lines of an entry or a ledger: close columns, their headings wrapped, leave its room to a number in a description. */
        .dense td, .dense th { padding-inline: 1mm; }
        .empty { padding: 6mm 0; color: #5c6670; text-align: center; }
        @yield('styles')
    </style>
</head>
<body>
    @section('header')
        @include('print.header')
    @show
    <main>
        @yield('content')
    </main>
</body>
</html>
