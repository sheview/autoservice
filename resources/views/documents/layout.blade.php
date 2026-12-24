{{-- Base of every PDF document (rendered by Gotenberg/Chromium, A4, margins set by the Gotenberg client). --}}
<!doctype html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    {{-- Thai font inline (EmbeddedFonts): no internet needed by the PDF service. --}}
    <style>{!! \App\Modules\Document\Support\EmbeddedFonts::css() !!}</style>
    <style>
        * { box-sizing: border-box; }
        body { font-family: 'Sarabun', 'Noto Sans Thai', 'Noto Sans', sans-serif; font-size: 10.5pt; line-height: 1.45; color: #000; margin: 0; }
        /* Nothing may run past the page: long names and dotted lines to fill in by hand wrap instead. */
        body { overflow-wrap: break-word; }
        img { max-width: 100%; }
        h1, h2, h3 { margin: 0; }
        .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #000; padding-bottom: 8px; }
        .company { font-size: 14pt; font-weight: 700; white-space: nowrap; }
        .doc-title { font-size: 12pt; font-weight: 600; }
        .doc-no { font-family: monospace; font-size: 12pt; font-weight: 700; text-align: right; white-space: nowrap; }
        .muted { color: #555; }
        .facts { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: 28px; row-gap: 5px; margin-top: 12px; }
        .fact { display: flex; gap: 8px; }
        .fact .label { width: 95px; flex-shrink: 0; color: #555; }
        .fact .value { flex: 1; min-width: 0; border-bottom: 1px dotted #999; min-height: 1.45em; }
        .times { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-top: 10px; font-size: 9.5pt; }
        .box { border: 1px solid #999; padding: 4px 8px; }
        section { margin-top: 14px; }
        section h2 { font-size: 10.5pt; font-weight: 600; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; table-layout: fixed; }
        th, td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; text-align: left; }
        th { font-weight: 600; background: #f3f3f3; }
        .num { text-align: right; }
        .center { text-align: center; }
        .signatures { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 48px; margin-top: 36px; text-align: center; page-break-inside: avoid; }
        .sign-line { border-bottom: 1px solid #000; height: 40px; margin: 0 24px; }
        .footer { margin-top: 20px; font-size: 8.5pt; color: #666; display: flex; justify-content: space-between; }
        .pre { white-space: pre-line; }
        tr { page-break-inside: avoid; }
        /* Serial numbers of the pieces of a line: wrap onto as many lines as needed, and a long list may run onto the next page. */
        .sn-list { display: flex; flex-wrap: wrap; gap: 2px 4px; margin-top: 2px; }
        .sn { font-family: monospace; font-size: 8.5pt; border: 1px solid #bbb; border-radius: 3px; padding: 0 3px; word-break: break-all; }
        .sn-back { text-decoration: line-through; color: #777; }
        tr.many-serials { page-break-inside: auto; }
        .revision { display: inline-block; border: 1px solid #000; padding: 0 6px; font-size: 9pt; font-weight: 600; margin-top: 2px; }
    </style>
    @if (! empty($forBrowser))
        {{-- Printed from the browser instead of the PDF service: set the page here and open the print dialog. --}}
        <style>
            @page { size: A4; margin: 12mm 14mm; }
            @media screen { body { max-width: 182mm; margin: 12mm auto; } }
            .print-bar { display: flex; gap: 10px; align-items: center; margin-bottom: 6mm; padding: 8px 12px; border: 1px solid #cbd5e1; border-radius: 6px; background: #f8fafc; font-size: 10pt; }
            .print-bar button { flex-shrink: 0; padding: 6px 14px; border: 0; border-radius: 4px; background: #0f766e; color: #fff; font: inherit; cursor: pointer; }
            @media print { .print-bar { display: none; } }
        </style>
        @if ($autoPrint ?? true)
            <script>window.addEventListener('load', () => setTimeout(() => window.print(), 300));</script>
        @endif
    @endif
    @stack('head')
</head>
<body>
    @if (! empty($forBrowser))
        <div class="print-bar">
            <button type="button" onclick="window.print()">{{ __('document.print_bar.button') }}</button>
            <span>{{ __('document.print_bar.hint') }}</span>
        </div>
    @endif
    @yield('content')

    {{-- A document may print its own footer instead: @php($ownFooter = true) in it. --}}
    @if (empty($ownFooter))
    <div class="footer">
        <span>
            @if ($provider = \App\Modules\Tenancy\Support\CompanyProfile::serviceProvider())
                {{ __('document.service_provider', ['name' => $provider]) }} ·
            @endif
            {{ __('document.page_note') }}
        </span>
        <span>{{ __('document.printed_at', ['at' => \App\Modules\Document\Support\ThaiDate::format(now(), true)]) }}</span>
    </div>
    @endif
</body>
</html>
