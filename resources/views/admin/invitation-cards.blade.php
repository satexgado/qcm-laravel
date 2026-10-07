<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cartes de convocation</title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; font-family: system-ui, "Segoe UI", Arial, sans-serif; background: #eef1f6; color: #0f1f3d; }
    .bar { position: sticky; top: 0; display: flex; flex-wrap: wrap; gap: 12px; align-items: center; justify-content: space-between; padding: 12px 20px; background: #fff; border-bottom: 1px solid #c5cfdf; }
    .bar button, .bar a { font: inherit; font-weight: 700; padding: 10px 16px; border-radius: 10px; border: 1.5px solid #1d4ed8; background: #1d4ed8; color: #fff; cursor: pointer; text-decoration: none; }
    .bar a { background: #fff; color: #1d4ed8; }
    .warn { margin: 16px 20px; padding: 12px 16px; border-radius: 10px; background: #fff4e0; border: 1px solid #e0a030; font-size: 14px; }
    .sheet { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0; max-width: 210mm; margin: 16px auto; }
    .card { padding: 6mm; border: 1px dashed #888; background: #fff; break-inside: avoid; page-break-inside: avoid; display: flex; flex-direction: column; align-items: center; gap: 2mm; text-align: center; min-height: 92mm; }
    .card .t { font-size: 10pt; color: #555; }
    .card .n { font-size: 15pt; font-weight: 800; }
    .card .k { font-size: 10pt; font-weight: 700; color: #1d4ed8; }
    .card svg { width: 46mm; height: 46mm; }
    .card .c { font-family: ui-monospace, Consolas, monospace; font-size: 15pt; font-weight: 800; letter-spacing: .12em; }
    .card .h { font-size: 8.5pt; color: #555; }
    @media print { @page { size: A4; margin: 8mm; } body { background: #fff; } .bar, .warn { display: none; } .sheet { margin: 0; max-width: none; } }
</style>
</head>
<body>
<div class="bar">
    <strong>{{ $cards->count() }} carte(s){{ $total > $cards->count() ? ' sur '.$total.' (limite 200 par planche : affinez la recherche)' : '' }}</strong>
    <span><a href="{{ route('admin.invitations') }}">Retour aux convocations</a>
    <button type="button" onclick="window.print()">Imprimer</button></span>
</div>
@unless ($hasAddress)
    <div class="warn" role="alert">Aucune adresse réseau détectée : les QR codes ne peuvent pas être générés. Vérifiez la connexion du PC au réseau de la salle ; les codes manuels figurent sur les cartes.</div>
@endunless
<div class="warn">Le QR contient l'adresse actuelle du PC. Si elle change (Wi-Fi reconnecté), réimprimez les cartes : le code manuel, lui, reste valable.</div>
<div class="sheet">
@forelse ($cards as $c)
    @php $i = $c['invitation']; @endphp
    <div class="card">
        <div class="t">{{ $title }}</div>
        <div class="n">{{ $i->participant->fullName() }}</div>
        <div class="k">{{ $i->type->label() }} · {{ $i->type->questions() }} questions · {{ $i->type->durationMin() }} min</div>
        @if ($c['svg']){!! $c['svg'] !!}@endif
        <div class="h">{{ $wifi ? 'Wi-Fi « '.$wifi.' » · ' : '' }}Scannez le QR code, ou saisissez ce code sur la page d'accueil :</div>
        <div class="c">{{ $i->code }}</div>
    </div>
@empty
    <p style="grid-column: 1 / -1; padding: 24px; text-align: center">Aucune convocation en attente à imprimer.</p>
@endforelse
</div>
</body>
</html>
