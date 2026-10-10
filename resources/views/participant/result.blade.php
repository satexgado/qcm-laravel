@extends('layouts.app')

@section('body')
@php
    $min = intdiv((int) $attempt->duration_sec, 60); $sec = str_pad((string) ($attempt->duration_sec % 60), 2, '0', STR_PAD_LEFT);
    $ok = $attempt->admis;
@endphp
<main class="flex flex-1 items-center justify-center px-4 py-8">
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
        </div>
    </div>
</main>
@endsection
