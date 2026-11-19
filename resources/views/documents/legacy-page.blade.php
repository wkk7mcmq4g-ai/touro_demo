<!doctype html>
<html lang="el">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
@isset($pdfUrl)
<meta name="viewport" content="width=device-width, initial-scale=1">
@endisset
<style>
    @page { margin: 10mm 12mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; color: #111; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 4pt; }
    td { padding: 1.5pt 5pt; vertical-align: middle; }
    .lp-grid td { border-bottom: 0.4pt solid #e3e3e3; }
    .lp-grid tr.lp-spacer td { border: 0; padding: 0; height: 4pt; }
    .lp-grid.lp-cols-3 td:first-child { width: 42%; }
    img { max-width: 100%; max-height: 22mm; }
    p, h1, h2, h3, h4 { margin: 0; }
    h3 { font-size: 13pt; }
    .ql-align-right { text-align: right; }
    .ql-align-center { text-align: center; }
    .ql-align-justify { text-align: justify; }
    .ql-size-huge { font-size: 16pt; }
    .ql-size-large { font-size: 13pt; }
    .ql-size-small { font-size: 8pt; }
</style>
@isset($pdfUrl)
{{-- On screen (not Dompdf): an A4-like sheet at phone width, with a bar to get the PDF. --}}
<style>
    html { background: #e9edf2; }
    body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; font-size: 13px; line-height: 1.35; }
    .lp-bar { position: sticky; top: 0; z-index: 1; display: flex; gap: 8px; justify-content: flex-end; padding: 8px 12px; background: #08345a; }
    .lp-bar a { display: inline-block; padding: 8px 14px; border-radius: 8px; background: #fff; color: #08345a; font-weight: 700; text-decoration: none; }
    .lp-sheet { max-width: 210mm; margin: 12px auto; padding: 14px; background: #fff; box-shadow: 0 1px 4px rgb(0 0 0 / .12); box-sizing: border-box; overflow-wrap: anywhere; }
    .lp-sheet td { padding: 3px 6px; }
    .lp-sheet img { max-height: 70px; height: auto; }
    @media (max-width: 600px) { .lp-sheet { margin: 0; box-shadow: none; padding: 10px; } }
    @media print { html { background: #fff; } .lp-bar { display: none; } .lp-sheet { margin: 0; box-shadow: none; } }
</style>
@endisset
</head>
<body>
@isset($pdfUrl)
<div class="lp-bar"><a href="{{ $pdfUrl }}" download="{{ $pdfName }}" data-pdf>PDF</a></div>
<div class="lp-sheet">{!! $body !!}</div>
<script>
// Android's Chrome saves a downloaded file by asking the server for it again, outside the
// driver's session: the server answered with the login page and the «PDF» would not open.
// So the PDF is fetched here, inside the session, and saved from memory (PHPRunner made its
// PDFs in the browser the same way). Anything unexpected falls back to the plain link.
document.querySelector('[data-pdf]').addEventListener('click', async (event) => {
    const link = event.currentTarget;
    if (!window.fetch || !window.URL || !URL.createObjectURL) return;
    event.preventDefault();
    link.textContent = '…';
    try {
        const response = await fetch(link.href, { credentials: 'same-origin' });
        if (!response.ok || !(response.headers.get('Content-Type') || '').includes('pdf')) throw new Error();
        const file = URL.createObjectURL(new Blob([await response.arrayBuffer()], { type: 'application/pdf' }));
        const save = document.createElement('a');
        save.href = file;
        save.download = link.getAttribute('download');
        document.body.appendChild(save);
        save.click();
        setTimeout(() => { URL.revokeObjectURL(file); save.remove(); }, 60000);
    } catch (e) {
        window.location.href = link.href;
    } finally {
        link.textContent = 'PDF';
    }
});
</script>
@else
{!! $body !!}
@endisset
</body>
</html>
