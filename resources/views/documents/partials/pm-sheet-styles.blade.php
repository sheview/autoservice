{{-- The styles of the PM inspection sheet (pm-sheet, pm-round-print). --}}
<style>
    body { font-size: 10pt; }
    .footer { display: none; }
    /* Fixed: wide content wraps inside the page instead of stretching the sheet past the paper. */
    .sheet { width: 100%; border: 0; table-layout: fixed; }
    .sheet > thead > tr > td, .sheet > tfoot > tr > td, .sheet > tbody > tr > td { border: 0; padding: 0; }
    .sign-space { height: 34mm; }
    .sign-block { position: fixed; bottom: 0; left: 0; right: 0; height: 32mm; background: #fff; border-top: 1px solid #000; padding-top: 2mm;
        display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6mm; text-align: center; font-size: 8.5pt; }
    .sign-block img { height: 13mm; max-width: 50mm; object-fit: contain; display: block; margin: 0 auto; }
    /* Signed by the customer: the lock line is the last line of the page foot, inside it (never spills to the next page). */
    .locked .sign-space { height: 38mm; }
    .locked .sign-block { height: 36mm; }
    .sign-block .lock { position: absolute; left: 0; right: 0; bottom: 0; font-size: 7pt; }
    .sign-block .line { border-bottom: 1px solid #000; height: 13mm; margin: 0 6mm; }
    .page { page-break-before: always; }
    .head { display: flex; justify-content: space-between; gap: 4mm; align-items: flex-start; border-bottom: 2px solid #000; padding-bottom: 6px; }
    .head > :first-child, .head > :first-child > :last-child { min-width: 0; }
    .head > :last-child, .head img { flex-shrink: 0; }
    .head .company { font-size: 12.5pt; white-space: normal; }
    .head .title { font-size: 11.5pt; }
    .head .qr { width: 22mm; text-align: center; font-size: 7pt; color: #555; }
    .head .qr svg { width: 22mm; height: 22mm; }
    .title { font-size: 12.5pt; font-weight: 700; }
    .counts { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 4px; text-align: center; }
    .counts div { border: 1px solid #999; padding: 4px; }
    .counts b { display: block; font-size: 14pt; }
    .result-passed { color: #166534; font-weight: 600; }
    .result-failed { color: #b91c1c; font-weight: 700; }
    .result-not_inspected { color: #555; }
    .pm-grid { width: 100%; margin: 3px 0; border-collapse: collapse; }
    .pm-grid th, .pm-grid td { border: 1px solid #ccc; padding: 1px 4px; font-size: 9pt; text-align: center; }
    .pm-grid td:first-child { text-align: left; }
    .grouped th, .grouped td { font-size: 8.5pt; padding: 2px 3px; }
    .grouped.turned { margin-bottom: 5mm; }
    .grouped.turned th, .grouped.turned td { font-size: 9.5pt; padding: 3px 5px; }
    .grouped.turned .code { font-family: monospace; white-space: nowrap; }
    .grouped.turned tbody th { text-align: left; }
    .grouped.turned tbody tr { break-inside: avoid; }
    .grouped.turned .blank { background: #fafafa; }
    .draft-mark { color: #b91c1c; border: 1px solid #b91c1c; padding: 0 6px; font-weight: 700; }
    .photos { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 6px; margin-top: 6px; }
    .photos img { width: 100%; height: 40mm; object-fit: cover; border: 1px solid #ccc; }
    .screen-only { position: absolute; top: 4mm; right: 4mm; }
    @media print { .screen-only { display: none; } }
    /* On screen the paper is a full A4 page: its margins are the padding of .sheet-wrap. */
    @media screen { body { background: #e5e5e5; max-width: 210mm; } .sheet-wrap { background: #fff; padding: 12mm 14mm; box-shadow: 0 0 6px rgba(0,0,0,.2); position: relative; }
        .sign-block { position: static; margin-top: 8mm; height: auto; } .sign-block .lock { position: static; grid-column: 1 / -1; } .sign-space { display: none; } .page { margin-top: 10mm; border-top: 2px dashed #bbb; padding-top: 10mm; } }
</style>
