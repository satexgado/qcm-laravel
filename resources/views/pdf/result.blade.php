<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 28px 36px 50px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #0f1b33; }
    .head { background: #0b2a5b; color: #fff; padding: 14px 16px; }
    .head h1 { margin: 0 0 3px; font-size: 16px; }
    .head p { margin: 0; font-size: 10px; }
    .info td { padding: 2px 0; font-size: 10px; }
    .info .k { color: #475569; width: 95px; }
    .score { border: 2px solid; padding: 8px; text-align: center; }
    .score .big { font-size: 24px; font-weight: bold; }
    table.det { width: 100%; border-collapse: collapse; margin-top: 8px; }
    table.det th { background: #0b2a5b; color: #fff; text-align: left; padding: 5px; font-size: 9px; }
    table.det td { border: 0.5px solid #d6dde8; padding: 5px; vertical-align: top; }
    table.det tr:nth-child(even) td { background: #f7f9fc; }
    .ok { color: #157347; font-weight: bold; } .ko { color: #b42318; font-weight: bold; }
    .expl { color: #475569; margin-top: 4px; }
    .foot { position: fixed; bottom: -30px; left: 0; right: 0; font-size: 8px; color: #475569; border-top: 0.5px solid #d6dde8; padding-top: 4px; }
</style>
</head>
<body>
@php
    $col = $attempt->admis ? '#157347' : '#b42318';
    $tint = $attempt->admis ? '#e7f4ec' : '#fdecea';
    $min = intdiv((int) $attempt->duration_sec, 60); $sec = str_pad((string) ($attempt->duration_sec % 60), 2, '0', STR_PAD_LEFT);
@endphp
<div class="head">
    <table width="100%"><tr>
        <td><h1>{{ $title }}</h1><p>Résultat individuel du QCM — {{ $attempt->typeLabel() }}</p></td>
        <td align="right" width="120">@if($logo)<img src="{{ $logo }}" style="max-height:44px;max-width:110px">@endif</td>
    </tr></table>
</div>

<table width="100%" style="margin-top:14px"><tr>
<td valign="top">
    <table class="info">
        <tr><td class="k">Nom</td><td><b>{{ $attempt->participant?->nom ?? 'Anonyme' }}</b></td></tr>
        <tr><td class="k">Prénom</td><td><b>{{ $attempt->participant?->prenom ?? '—' }}</b></td></tr>
        <tr><td class="k">Date et heure</td><td><b>{{ $attempt->started_at->format('d/m/Y \à H:i') }}</b></td></tr>
        <tr><td class="k">Durée utilisée</td><td><b>{{ $min }} min {{ $sec }} s</b></td></tr>
        <tr><td class="k">Type de test</td><td><b>{{ $attempt->typeLabel() }}</b></td></tr>
        <tr><td class="k">Tentative</td><td><b>n° {{ $attempt->number }}</b></td></tr>
        <tr><td class="k">Soumission</td><td><b>{{ $attempt->modeLabel() }}</b></td></tr>
    </table>
</td>
<td valign="top" width="230">
    <div class="score" style="border-color:{{ $col }};background:{{ $tint }};color:{{ $col }}">
        <div class="big">{{ rtrim(rtrim(number_format((float) ($attempt->score), 2, ',', ''), '0'), ',') }} / {{ $attempt->total }}</div>
        <div style="font-size:13px;font-weight:bold">{{ $attempt->pct }} %</div>
        <div style="font-size:15px;font-weight:bold;margin-top:3px">{{ $attempt->admis ? 'ADMIS' : 'NON ADMIS' }}</div>
        <div style="font-size:8px;color:#475569;margin-top:3px">Seuil de réussite : {{ $attempt->threshold }} %</div>
    </div>
</td></tr></table>

@if (($review ?? 'full') !== 'score' && ! empty($themes))
<h3 style="margin:14px 0 0;font-size:12px">Résultats par thème</h3>
<table class="det">
    <thead><tr><th>Thème</th><th width="90">Points</th><th width="60">%</th></tr></thead>
    <tbody>
    @foreach ($themes as $th)
        <tr><td>{{ $th['name'] }}</td><td align="center">{{ rtrim(rtrim(number_format((float) ($th['points']), 2, ',', ''), '0'), ',') }} / {{ $th['total'] }}</td><td align="center">{{ $th['pct'] }} %</td></tr>
    @endforeach
    </tbody>
</table>
@endif

@if (($review ?? 'full') === 'full')
<h3 style="margin:14px 0 0;font-size:12px">Détail des réponses</h3>
<table class="det">
    <thead><tr><th width="22">N°</th><th>Question et explication</th><th width="105">Réponse donnée</th><th width="105">Bonne réponse</th><th width="50">Résultat</th></tr></thead>
    <tbody>
    @foreach($items as $it)
        <tr>
            <td align="center">{{ $it['num'] }}</td>
            <td>{{ $it['text'] }}<div class="expl">Explication : {{ $it['explanation'] }}</div></td>
            <td>{{ $it['given'] }}</td>
            <td>{{ $it['correct'] }}</td>
            @php $st = $it['state'] ?? ($it['ok'] ? 'full' : 'none'); @endphp
            <td class="{{ $st === 'full' ? 'ok' : 'ko' }}">{{ $st === 'full' ? 'Correct' : ($st === 'partial' ? 'Partiel ('.rtrim(rtrim(number_format((float) ($it['points']), 2, ',', ''), '0'), ',').' pt)' : 'Incorrect') }}</td>
        </tr>
    @endforeach
    </tbody>
</table>
@endif

<div class="foot">Document généré le {{ now()->format('d/m/Y \à H:i') }}</div>
</body>
</html>
