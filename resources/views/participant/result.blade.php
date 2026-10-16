@extends('layouts.app')

@section('body')
@php
    $min = intdiv((int) $attempt->duration_sec, 60); $sec = str_pad((string) ($attempt->duration_sec % 60), 2, '0', STR_PAD_LEFT);
    $ok = $attempt->admis;
    $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');
    $wrong = collect($items ?? [])->filter(fn ($i) => ($i['state'] ?? 'none') !== 'full')->count();
@endphp
<main class="flex flex-1 flex-col items-center gap-5 px-4 py-8">
    <div class="card w-full max-w-[560px] overflow-hidden">
        <div class="flex flex-col gap-1.5 bg-navy px-7 py-[26px] text-white">
            <h1 class="text-[26px] font-extrabold">Merci{{ $attempt->participant ? ', '.$attempt->participant->prenom : '' }} !</h1>
            <p class="text-base text-[#dce5f5]">Votre QCM a bien été enregistré.</p>
        </div>
        <div class="flex flex-col gap-5 p-7">
            @if ($attempt->submit_mode === 'auto')
                <p role="status" class="rounded-[10px] bg-warn-soft px-3.5 py-3 text-[15px] leading-normal text-warn-ink">Le temps est écoulé : votre QCM a été soumis automatiquement avec les réponses déjà données.</p>
            @endif
            <div class="flex flex-col items-center gap-1.5 rounded-[14px] border-2 p-[22px] text-center {{ $ok ? 'border-ok bg-ok-soft text-ok-ink' : 'border-bad bg-bad-soft text-bad-ink' }}">
                <div class="text-[46px] font-extrabold leading-none tabular-nums">{{ rtrim(rtrim(number_format((float) ($attempt->score), 2, ',', ''), '0'), ',') }} / {{ $attempt->total }}</div>
                <div class="text-[19px] font-bold">{{ $attempt->pct }} %</div>
                <div class="mt-1.5 rounded-full px-4 py-1.5 text-base font-extrabold tracking-wide text-white {{ $ok ? 'bg-ok' : 'bg-bad' }}">{{ $ok ? 'ADMIS' : 'NON ADMIS' }}</div>
            </div>
            <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-2.5 text-[15px]">
                <dt class="text-muted">Durée utilisée</dt><dd class="text-right font-bold">{{ $min }} min {{ $sec }} s</dd>
                <dt class="text-muted">Type de test</dt><dd class="text-right font-bold">{{ $attempt->typeLabel() }}</dd>
                <dt class="text-muted">Tentative</dt><dd class="text-right font-bold">n° {{ $attempt->number }}</dd>
                <dt class="text-muted">Soumission</dt><dd class="text-right font-bold">{{ $attempt->modeLabel() }}</dd>
                <dt class="text-muted">Seuil de réussite</dt><dd class="text-right font-bold">{{ $attempt->threshold }} %</dd>
            </dl>
            <a href="{{ route('attempt.pdf', $attempt->token) }}" class="btn-primary min-h-[56px] text-[17px]">Télécharger mon résultat (PDF)</a>
            <a href="{{ route('home') }}" class="btn-outline min-h-[50px] text-base">Retour à l'accueil</a>
            <p class="text-center text-[13px] leading-snug text-muted">Si le formateur rouvre votre test, vous y serez ramené automatiquement.</p>
        </div>
    </div>
    @if (! empty($themes))
        <section class="card w-full max-w-[860px] p-5 sm:p-7" aria-labelledby="r-themes">
            <h2 id="r-themes" class="mb-3 text-xl font-extrabold text-navy">Résultats par thème</h2>
            <ul class="flex list-none flex-col gap-3.5">
                @foreach ($themes as $th)
                    @php $good = $th['pct'] >= (int) $attempt->threshold; @endphp
                    <li class="flex flex-col gap-1.5">
                        <div class="flex flex-wrap items-baseline justify-between gap-2 text-[15px]">
                            <span class="font-semibold">{{ $th['name'] }}</span>
                            <span class="font-bold tabular-nums {{ $good ? 'text-ok-ink' : 'text-bad-ink' }}">{{ $fmt($th['points']) }} / {{ $th['total'] }} · {{ $th['pct'] }} %</span>
                        </div>
                        <div class="h-2.5 overflow-hidden rounded-full bg-[#e5eaf2]" role="img" aria-label="{{ $th['pct'] }} % de réussite"><div class="h-full rounded-full {{ $good ? 'bg-ok' : 'bg-[#e0a030]' }}" style="width: {{ $th['pct'] }}%"></div></div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    @if (count($items ?? []))
        <section class="card w-full max-w-[860px] p-5 sm:p-7" aria-labelledby="r-detail" x-data="{ errorsOnly: false, all: false }">
            <h2 id="r-detail" class="text-xl font-extrabold text-navy">Détail de vos réponses</h2>
            <div class="mb-4 mt-3 flex flex-wrap items-center gap-2">
                <button type="button" @click="errorsOnly = false" :aria-pressed="!errorsOnly" :class="!errorsOnly ? 'bg-navy text-white' : 'border-[1.5px] border-[#c5cfdf] bg-white text-brand'" class="btn min-h-11 rounded-full px-4 text-sm">Toutes ({{ count($items) }})</button>
                <button type="button" @click="errorsOnly = true" :aria-pressed="errorsOnly" :class="errorsOnly ? 'bg-navy text-white' : 'border-[1.5px] border-[#c5cfdf] bg-white text-brand'" class="btn min-h-11 rounded-full px-4 text-sm">Seulement mes erreurs ({{ $wrong }})</button>
                <span class="flex-1"></span>
                <button type="button" @click="all = !all" class="btn min-h-11 rounded-full border-[1.5px] border-[#c5cfdf] bg-white px-4 text-sm text-brand" x-text="all ? 'Tout replier' : 'Tout déplier'"></button>
            </div>
            @if ($wrong === 0)<p class="mb-3 rounded-[10px] bg-ok-soft px-3.5 py-3 text-[15px] font-semibold text-ok-ink" x-show="errorsOnly" x-cloak>Aucune erreur : toutes vos réponses sont justes.</p>@endif
            <ol class="flex list-none flex-col gap-3">
                @foreach ($items as $it)
                    @php
                        $st = $it['state'] ?? 'none';
                        $none = ($it['given'] ?? '') === 'Sans réponse';
                    @endphp
                    <li x-show="!errorsOnly || {{ $st === 'full' ? 'false' : 'true' }}" class="flex flex-col gap-2 rounded-[14px] border p-4 {{ $st === 'full' ? 'border-line bg-white' : ($st === 'partial' ? 'border-warn bg-[#fffaf0]' : 'border-[#f0c4c4] bg-[#fff8f8]') }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-[13px] font-semibold text-muted">Question {{ $it['num'] }} · {{ $it['theme'] }}</span>
                            @if ($st === 'full')<span class="badge-ok !text-xs">Correct</span>
                            @elseif ($st === 'partial')<span class="rounded-full bg-warn-soft px-2.5 py-1 text-xs font-extrabold text-warn-ink">Partiel · {{ $fmt($it['points']) }} pt</span>
                            @elseif ($none)<span class="rounded-full bg-[#eef1f6] px-2.5 py-1 text-xs font-extrabold text-muted">Sans réponse</span>
                            @else<span class="badge-bad !text-xs">Incorrect</span>@endif
                        </div>
                        <div class="text-base font-semibold leading-snug">{{ $it['text'] }}</div>
                        <div class="text-[15px] leading-snug"><span class="text-muted">Votre réponse : </span><strong>{{ $it['given'] }}</strong></div>
                        @if ($st !== 'full')<div class="text-[15px] leading-snug"><span class="text-muted">Bonne réponse : </span><strong class="text-ok-ink">{{ $it['correct'] }}</strong></div>@endif
                        @if (trim((string) $it['explanation']) !== '')
                            <details :open="all" class="rounded-[10px] bg-[#f3f6fb] px-3.5 py-2.5 text-sm leading-snug">
                                <summary class="cursor-pointer select-none py-1 font-bold text-brand">Explication</summary>
                                <div class="pt-1 text-[#334155]">{{ $it['explanation'] }}</div>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
</main>
<script>
    // Test rouvert par le formateur : on revient au quiz. Interrogation légère (statut seul), arrêtée après 40 minutes.
    (function () {
        var url = @js(route('attempt.status', $attempt->token)), started = Date.now();
        var timer = setInterval(function () {
            if (document.visibilityState !== 'visible') return;
            if (Date.now() - started > 40 * 60 * 1000) { clearInterval(timer); return; }
            fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
                if (d && d.status === 'en_cours') { clearInterval(timer); window.location.reload(); }
            }).catch(function () {});
        }, 20000);
    })();
</script>
@endsection
