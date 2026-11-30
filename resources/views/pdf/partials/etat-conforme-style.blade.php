{{-- resources/views/pdf/partials/etat-conforme-style.blade.php --}}
{{-- Le CSS de la trame « état conforme au classeur soumis » : collectif budgétaire et
     budget programme rendent les mêmes tableaux, donc avec les mêmes largeurs et sauts. --}}
<style>
    @page { margin: 12mm 7mm 11mm 7mm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 6.8pt; color: #111; }
    h1 { font-size: 12pt; margin: 0 0 2px 0; text-align: center; }
    h2 { font-size: 9pt; margin: 10px 0 4px 0; color: #1f3a68; border-bottom: 1px solid #1f3a68; padding-bottom: 2px; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    thead { display: table-header-group; }
    th { background: #e5e7eb; font-weight: bold; text-align: center; font-size: 6.2pt; }
    td { word-wrap: break-word; overflow-wrap: break-word; vertical-align: top; }
    .num { text-align: right; white-space: nowrap; font-size: 6.5pt; }
    .centre { text-align: center; }
    .lib { font-size: 6.4pt; line-height: 1.12; }
    .bandeau td { color: #fff; font-weight: bold; text-align: center; font-size: 7.6pt; }
    .titre td, .rubrique td { background: #e5e7eb; font-weight: bold; }
    .sous td { background: #f3f4f6; font-weight: bold; }
    .general td { color: #fff; font-weight: bold; }
    .gris { color: #555; }
    .saut { page-break-before: always; }
    tr { page-break-inside: avoid; }
    .pied { position: fixed; bottom: -7mm; left: 0; right: 0; font-size: 6pt; color: #777; text-align: center; }
</style>
