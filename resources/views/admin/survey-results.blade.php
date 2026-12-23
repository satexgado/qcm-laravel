@extends('layouts.admin')

@section('content')
@php $typeLabels = ['choix_unique' => 'Choix unique', 'choix_multiple' => 'Choix multiple', 'echelle' => 'Échelle de 1 à 5', 'texte' => 'Réponse libre', 'nuage' => 'Nuage de mots']; @endphp
<div class="mx-auto flex w-full max-w-[980px] flex-col gap-4">
    @if (session('status'))<div role="status" class="rounded-[10px] bg-brand-soft px-4 py-3 text-sm font-semibold text-navy">{{ session('status') }}</div>@endif

    <div class="panel flex flex-wrap items-center gap-3 !p-4">
        <div class="flex flex-1 flex-col gap-0.5">
            <h2 class="text-xl font-extrabold text-navy">{{ $survey->title }}</h2>
            <div class="text-sm text-muted">{{ $survey->modeLabel() }} · <span class="font-bold">{{ $survey->statusLabel() }}</span> · code <b class="font-mono tracking-widest">{{ $survey->join_code }}</b>
                · {{ $survey->anonymity === 'anonyme' ? 'anonyme' : ($survey->anonymity === 'prenom' ? 'prénom facultatif' : 'nominatif') }}</div>
        </div>
        <a href="{{ route('admin.surveys') }}" class="btn-outline btn-sm">← Liste</a>
        <a href="{{ route('admin.surveys.export', $survey) }}" class="btn-primary btn-sm">Exporter Excel</a>
        <a href="{{ route('admin.surveys.pdf', $survey) }}" class="btn-outline btn-sm">PDF</a>
    </div>

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="panel text-center"><div class="text-3xl font-extrabold text-navy">{{ $r['respondents'] }}</div><div class="text-sm text-muted">participant(s)</div></div>
        <div class="panel text-center"><div class="text-3xl font-extrabold text-navy">{{ $r['completed'] }}</div><div class="text-sm text-muted">ont terminé{{ $survey->isDirect() ? ' (non suivi en direct)' : '' }}</div></div>
        <div class="panel text-center"><div class="text-3xl font-extrabold text-navy">{{ count($r['items']) }}</div><div class="text-sm text-muted">question(s)</div></div>
    </div>

    @foreach ($r['items'] as $k => $row)
        @php $item = $row['item']; $res = $row['result']; @endphp
        <section class="panel flex flex-col gap-3 !p-5">
            <div class="flex flex-wrap items-center gap-2"><span class="chip">Question {{ $k + 1 }}</span><span class="text-[13px] text-muted">{{ $typeLabels[$item->type] }} · {{ $res['n'] }} réponse(s){{ $r['respondents'] ? ' sur '.$r['respondents'] : '' }}</span></div>
            <h3 class="text-lg font-bold">{{ $item->text }}</h3>

            @if (isset($res['options']))
                @foreach ($res['options'] as $o)
                    <div class="flex flex-col gap-1">
                        <div class="flex justify-between gap-3 text-[15px]"><span>{{ $o['label'] }}</span><b class="whitespace-nowrap">{{ $o['count'] }} · {{ $o['pct'] }} %</b></div>
                        <div class="h-3 rounded-full bg-brand-soft"><div class="h-3 rounded-full bg-brand" style="width: {{ $o['pct'] }}%"></div></div>
                    </div>
                @endforeach
            @elseif (isset($res['dist']))
                @php $max = max(1, ...$res['dist']); @endphp
                <div class="flex h-32 items-end gap-2">
                    @foreach ($res['dist'] as $v => $c)
                        <div class="flex h-full flex-1 flex-col items-center justify-end gap-1"><span class="text-xs font-bold">{{ $c }}</span><div class="w-full rounded-t-md bg-brand" style="height: {{ max(4, $c / $max * 100) }}%"></div><span class="text-sm font-extrabold">{{ $v + 1 }}</span></div>
                    @endforeach
                </div>
                @if ($res['avg'] !== null)<div class="text-[15px] font-bold">Moyenne : {{ str_replace('.', ',', (string) $res['avg']) }} / 5</div>@endif
            @elseif (isset($res['words']))
                @php $maxW = max(1, ...array_column($res['words'], 'count') ?: [1]); @endphp
                <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                    @forelse ($res['words'] as $w)<span class="font-extrabold text-navy" style="font-size: {{ 14 + round(26 * $w['count'] / $maxW) }}px" title="{{ $w['count'] }} fois">{{ $w['word'] }}</span>@empty<span class="text-sm text-muted">Aucun mot.</span>@endforelse
                </div>
            @elseif (isset($res['texts']))
                @forelse ($res['texts'] as $t)
                    <div class="flex items-start gap-3 rounded-[10px] border border-line p-3 {{ $t['hidden'] ? 'bg-[#f3f6fb] opacity-60' : '' }}">
                        <div class="flex-1"><div class="text-[15px]">{{ $t['text'] }}</div>@if ($t['author'])<div class="text-[13px] text-muted">{{ $t['author'] }}</div>@endif</div>
                        <form method="POST" action="{{ route('admin.surveys.responses.hide', [$survey, $t['id']]) }}">@csrf<input type="hidden" name="hidden" value="{{ $t['hidden'] ? 0 : 1 }}">
                            <button class="btn btn-sm border-[1.5px] border-line bg-white">{{ $t['hidden'] ? 'Ré-afficher' : 'Masquer' }}</button></form>
                    </div>
                @empty
                    <span class="text-sm text-muted">Aucune réponse.</span>
                @endforelse
            @endif
        </section>
    @endforeach

    @if ($survey->qa_enabled)
        @php $qa = $survey->qaQuestions()->where('status', '!=', 'masquee')->orderByDesc('votes_count')->orderBy('id')->get(); @endphp
        <section class="panel flex flex-col gap-2 !p-5">
            <h3 class="text-lg font-bold">Questions du public ({{ $qa->count() }})</h3>
            @forelse ($qa as $q)<div class="flex gap-3 border-b border-[#eef1f6] py-2 text-[15px]"><b class="w-14 whitespace-nowrap text-navy">▲ {{ $q->votes_count }}</b><span class="flex-1">{{ $q->text }}</span><span class="text-[13px] text-muted">{{ $q->status === 'repondue' ? 'Répondue' : ($q->status === 'en_attente' ? 'En attente' : '') }}</span></div>@empty<span class="text-sm text-muted">Aucune question.</span>@endforelse
        </section>
    @endif
</div>
@endsection
