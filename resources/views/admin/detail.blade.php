@extends('layouts.admin')

@section('content')
@php $done = $attempt->isDone(); $p = $attempt->participant; @endphp
<a href="{{ route('admin.results') }}" class="text-sm font-semibold">← Retour aux résultats</a>

<div class="panel flex flex-col gap-3.5 !p-5">
    <div class="flex flex-col gap-1">
        <h2 class="text-[22px] font-extrabold text-navy">{{ $attempt->holderName() }}</h2>
        <span class="text-sm text-muted">
            {{ $attempt->typeLabel() }} · Tentative n° {{ $attempt->number }} · {{ $attempt->started_at->format('d/m/Y \à H:i') }}
            @if ($done) · {{ intdiv($attempt->duration_sec, 60) }} min {{ str_pad((string) ($attempt->duration_sec % 60), 2, '0', STR_PAD_LEFT) }} s · Soumission {{ mb_strtolower($attempt->modeLabel()) }} @endif
        </span>
    </div>
    <div class="flex flex-wrap items-center gap-2.5">
        <span class="text-[22px] font-extrabold tabular-nums">{{ $done ? rtrim(rtrim(number_format((float) ($attempt->score), 2, ',', ''), '0'), ',').' / '.$attempt->total.' · '.$attempt->pct.' %' : 'Tentative en cours' }}</span>
        @if ($done)
            <span class="rounded-full px-3 py-1 text-sm font-extrabold text-white {{ $attempt->admis ? 'bg-ok' : 'bg-bad' }}">{{ $attempt->admis ? 'Admis' : 'Non admis' }}</span>
        @else
            <span class="badge-open">En cours</span>
        @endif
        <span class="flex-1"></span>
        @if ($done)
            <a href="{{ route('admin.results.pdf', $attempt) }}" class="btn-outline">Télécharger le PDF</a>
            @if (! $attempt->type->isTraining() && $p)
                <form method="POST" action="{{ route('admin.results.reinvite', $attempt) }}">@csrf
                    <button class="btn-primary">Nouvelle convocation</button>
                </form>
            @endif
        @endif
    </div>
</div>

@if ($attempt->late_sync_count > 0)
    <div role="status" class="rounded-[14px] border border-warn bg-warn-soft p-4 text-sm text-warn-ink">
        <strong>{{ $attempt->late_sync_count }} réponse(s) synchronisée(s) après l'échéance</strong> (délai de grâce) : elles ont été données avant la fin du temps mais envoyées en retard, par exemple après une coupure du Wi-Fi.
    </div>
@endif

@if (! empty($leaves['items']))
    @php $fmt = fn (int $s) => intdiv($s, 60).' min '.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT).' s'; @endphp
    <div class="panel flex flex-col gap-2.5 {{ $leaves['count'] ? '!border-warn !bg-warn-soft' : '' }}">
        <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h3 class="text-base font-extrabold {{ $leaves['count'] ? 'text-warn-ink' : 'text-navy' }}">Sorties de la page pendant le test</h3>
            <span class="text-sm font-bold">{{ $leaves['count'] }} sortie(s) significative(s) · {{ $fmt($leaves['away']) }} hors de la page</span>
        </div>
        <ol class="flex list-none flex-col gap-1 text-sm">
            @foreach ($leaves['items'] as $l)
                <li class="{{ $l['significant'] ? '' : 'text-muted' }}">À <strong>{{ $fmt($l['at']) }}</strong> après le début : absent <strong>{{ $fmt($l['dur']) }}</strong>@unless ($l['significant']) <em>(brève, non comptée)</em>@endunless</li>
            @endforeach
        </ol>
        <p class="text-[13px] leading-snug text-muted">Un écran qui se verrouille, une notification ou un rechargement de la page comptent aussi comme des sorties : à interpréter avec prudence.</p>
    </div>
@endif

<ol class="panel flex list-none flex-col !px-5 !py-2">
    @foreach ($items as $it)
        <li class="flex flex-col gap-1.5 border-b border-[#eef1f6] py-3.5 last:border-0">
            <div class="flex items-start justify-between gap-2.5">
                <span class="text-[15px] font-bold leading-snug">{{ $it['num'] }}. {{ $it['text'] }}</span>
                @php $state = $it['state'] ?? ($it['ok'] === null ? null : ($it['ok'] ? 'full' : 'none')); @endphp
                @if ($state === 'full')<span class="badge-ok flex-none !text-xs">Correct</span>@elseif ($state === 'partial')<span class="flex-none rounded-full bg-warn-soft px-2.5 py-1 text-xs font-extrabold text-warn-ink">Partiel · {{ rtrim(rtrim(number_format((float) ($it['points']), 2, ',', ''), '0'), ',') }} pt</span>@elseif ($state === 'none')<span class="badge-bad flex-none !text-xs">Incorrect</span>@endif
            </div>
            <div class="text-sm leading-snug"><span class="text-muted">Réponse donnée : </span><strong>{{ $it['given'] }}</strong></div>
            <div class="text-sm leading-snug"><span class="text-muted">Bonne réponse : </span><strong class="text-ok-ink">{{ $it['correct'] }}</strong></div>
            <div class="text-[13px] leading-snug text-muted">{{ $it['explanation'] }}</div>
        </li>
    @endforeach
</ol>
@endsection
