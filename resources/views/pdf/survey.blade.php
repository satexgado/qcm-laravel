<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 11px; color: #0f1b33; }
    h1 { font-size: 18px; margin: 0 0 2px; color: #0b2a5b; }
    .head { background: #0b2a5b; color: #fff; padding: 12px 16px; margin-bottom: 14px; }
    .head h1 { color: #fff; } .head .sub { font-size: 10px; color: #c9d6ee; }
    .kpi { margin-bottom: 12px; } .kpi span { display: inline-block; margin-right: 22px; }
    .kpi b { font-size: 16px; color: #0b2a5b; }
    .q { margin-bottom: 14px; page-break-inside: avoid; }
    .q h2 { font-size: 12.5px; margin: 0 0 4px; } .q .meta { color: #475569; font-size: 9.5px; margin-bottom: 5px; }
    .row { margin-bottom: 4px; } .row .lab { display: inline-block; width: 52%; vertical-align: middle; } .row .val { display: inline-block; width: 12%; text-align: right; font-weight: bold; vertical-align: middle; }
    .bar { display: inline-block; width: 30%; height: 8px; background: #e8eef8; vertical-align: middle; } .bar i { display: block; height: 8px; background: #123b7a; }
    .txt { border-left: 3px solid #dde3ee; padding: 2px 8px; margin-bottom: 3px; }
    .foot { margin-top: 10px; font-size: 9px; color: #64748b; }
</style>
</head>
<body>
<div class="head">
    @if ($logo)<img src="{{ $logo }}" alt="" style="height: 28px; float: right;">@endif
    <h1>{{ $survey->title }}</h1>
    <div class="sub">{{ $title }} · {{ $survey->modeLabel() }} · édité le {{ now()->format('d/m/Y H:i') }}</div>
</div>
@if ($survey->description)<p>{{ $survey->description }}</p>@endif
<div class="kpi"><span><b>{{ $r['respondents'] }}</b> participant(s)</span><span><b>{{ $r['completed'] }}</b> ont terminé</span><span><b>{{ count($r['items']) }}</b> question(s)</span></div>

@foreach ($r['items'] as $k => $row)
    @php $item = $row['item']; $res = $row['result']; @endphp
    <div class="q">
        <h2>{{ $k + 1 }}. {{ $item->text }}</h2>
        <div class="meta">{{ $res['n'] }} réponse(s)</div>
        @if (isset($res['options']))
            @foreach ($res['options'] as $o)<div class="row"><span class="lab">{{ $o['label'] }}</span><span class="bar"><i style="width: {{ $o['pct'] }}%"></i></span><span class="val">{{ $o['count'] }} ({{ $o['pct'] }} %)</span></div>@endforeach
        @elseif (isset($res['dist']))
            @foreach ($res['dist'] as $v => $c)<div class="row"><span class="lab">Note {{ $v + 1 }}</span><span class="bar"><i style="width: {{ $res['n'] ? round($c / $res['n'] * 100) : 0 }}%"></i></span><span class="val">{{ $c }}</span></div>@endforeach
            @if ($res['avg'] !== null)<div><b>Moyenne : {{ str_replace('.', ',', (string) $res['avg']) }} / 5</b></div>@endif
        @elseif (isset($res['words']))
            @forelse ($res['words'] as $w)<span style="font-size: {{ 10 + min(10, $w['count']) }}px; margin-right: 10px;"><b>{{ $w['word'] }}</b> ({{ $w['count'] }})</span>@empty Aucun mot.@endforelse
        @elseif (isset($res['texts']))
            @foreach (array_slice(array_filter($res['texts'], fn ($t) => ! $t['hidden']), 0, 60) as $t)<div class="txt">{{ $t['text'] }}@if ($t['author']) <i>— {{ $t['author'] }}</i>@endif</div>@endforeach
        @endif
    </div>
@endforeach
<div class="foot">Document généré par l'application — {{ $title }}.</div>
</body>
</html>
