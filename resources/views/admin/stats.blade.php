@extends('layouts.admin')

@section('content')
<form method="GET" action="{{ route('admin.stats') }}" class="panel flex flex-wrap items-end gap-3">
    <div class="flex flex-[1_1_260px] flex-col gap-1.5">
        <label for="st-type" class="text-[13px] font-bold text-[#334155]">Type de test</label>
        <select id="st-type" name="type" class="input-sm" onchange="this.form.submit()">
            @foreach ($typeOptions as $v => $l)<option value="{{ $v }}" @selected($filter === $v)>{{ $l }}</option>@endforeach
        </select>
    </div>
    <noscript><button class="btn-primary min-h-[46px]">Filtrer</button></noscript>
</form>
<div class="grid grid-cols-[repeat(auto-fit,minmax(170px,1fr))] gap-3">
    @foreach ($kpis as $k)
        <div class="panel flex flex-col gap-1.5">
            <span class="text-[13px] font-bold text-muted">{{ $k['label'] }}</span>
            <span class="text-[26px] font-extrabold tabular-nums text-navy">{{ $k['value'] }}</span>
        </div>
    @endforeach
</div>

@if ($n === 0)
    <div class="panel py-8 text-center text-[15px] text-muted">Les statistiques apparaîtront dès qu'un participant aura terminé le QCM.</div>
@else
    <div class="panel flex flex-col gap-3.5 !p-[18px]">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h2 class="text-lg font-extrabold text-navy">Répartition des scores (en %)</h2>
            @if ($single)<span class="text-[13px] text-muted">En vert : barres au-dessus du seuil de réussite ({{ $single->threshold() }} %)</span>@endif
        </div>
        <div class="flex h-[200px] items-end gap-2 border-b border-[#c5cfdf] pt-5">
            @foreach ($hist as $b)
                <div class="flex h-full min-w-0 flex-1 flex-col items-center justify-end gap-1">
                    <span class="text-[13px] font-bold">{{ $b['count'] }}</span>
                    <div class="min-h-0.5 w-full max-w-14 rounded-t-md {{ $b['pass'] === true ? 'bg-ok' : 'bg-brand' }}" style="height: {{ $b['h'] }}%"></div>
                </div>
            @endforeach
        </div>
        <div class="flex gap-2">
            @foreach ($hist as $b)<span class="min-w-0 flex-1 text-center text-xs text-muted">{{ $b['label'] }}</span>@endforeach
        </div>
    </div>

    <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,420px),1fr))] gap-4">
        <div class="panel flex flex-col gap-3 !p-[18px]">
            <h2 class="text-lg font-extrabold text-navy">Questions les plus ratées</h2>
            @foreach ($missed as $m)
                <div class="flex flex-col gap-1.5 border-b border-[#eef1f6] pb-2.5">
                    <div class="flex justify-between gap-2.5">
                        <span class="text-sm leading-snug"><strong class="text-navy">{{ $m['code'] }}</strong> {{ $m['text'] }}</span>
                        <span class="flex-none text-sm font-extrabold text-bad-ink">{{ $m['fail'] }} %</span>
                    </div>
                    <div class="h-2 rounded bg-[#f1f4f9]"><div class="h-2 rounded bg-bad" style="width: {{ $m['fail'] }}%"></div></div>
                    <span class="text-xs text-muted">{{ $m['meta'] }}</span>
                </div>
            @endforeach
        </div>
        <div class="panel flex flex-col gap-3 !p-[18px]">
            <h2 class="text-lg font-extrabold text-navy">Taux de réussite par thème</h2>
            @foreach ($themeStats as $t)
                <div class="flex flex-col gap-1.5">
                    <div class="flex justify-between gap-2.5"><span class="text-sm">{{ $t['theme'] }}</span><span class="flex-none text-sm font-extrabold text-navy">{{ $t['pct'] }} %</span></div>
                    <div class="h-2 rounded bg-[#f1f4f9]"><div class="h-2 rounded {{ $t['ok'] === null ? 'bg-brand' : ($t['ok'] ? 'bg-ok' : 'bg-bad') }}" style="width: {{ $t['pct'] }}%"></div></div>
                </div>
            @endforeach
        </div>
    </div>
@endif
@endsection
