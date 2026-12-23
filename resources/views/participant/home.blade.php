@extends('layouts.app')

@php
    $durationLabel = fn (int $m) => $m === 60 ? '1 heure' : ($m % 60 === 0 ? ($m / 60).' heures' : $m.' min');
@endphp

@section('body')
<main class="flex flex-1 flex-col items-center justify-center gap-4 px-4 py-8">
    <div class="card w-full max-w-[600px] overflow-hidden">
        <div class="flex flex-col gap-1.5 bg-navy px-7 pb-6 pt-7 text-white">
            <div class="text-[13px] font-semibold uppercase tracking-[0.08em] text-[#c9d6ee]">QCM d'évaluation</div>
            <h1 class="text-[28px] font-extrabold leading-tight">{{ \App\Models\Setting::get('title') }}</h1>
        </div>

        <div class="flex flex-col gap-6 p-7">
            @if (\App\Models\Setting::startsLocked())
                <div role="status" class="rounded-xl border-2 border-warn bg-warn-soft p-4 text-[15px] font-bold text-warn-ink">Les départs sont verrouillés par le formateur : patientez, il vous donnera le signal.</div>
            @endif
            {{-- Test en cours retrouvé sur cet appareil (sans cookie de session) --}}
            <div x-data="resumeLocal({{ $resume ? 'true' : 'false' }})" x-show="found" x-cloak role="status" class="flex flex-col gap-2.5 rounded-xl border-2 border-warn bg-warn-soft p-4">
                <div class="text-[15px] font-bold text-warn-ink">Vous avez un test en cours sur cet appareil.</div>
                <a :href="found" x-text="label" class="btn-primary min-h-[48px] text-base"></a>
            </div>
            @if ($resume)
                <div role="status" class="flex flex-col gap-2.5 rounded-xl border-2 border-warn bg-warn-soft p-4">
                    <div class="text-[15px] font-bold text-warn-ink">Vous avez un test en cours ({{ $resume->typeLabel() }}).</div>
                    <a href="{{ route('attempt.show', $resume->token) }}" class="btn-primary min-h-[48px] text-base">Reprendre mon test</a>
                </div>
            @endif

            {{-- Évaluation : sur convocation --}}
            <form method="POST" action="{{ route('evaluation.start') }}" class="flex flex-col gap-3">
                @csrf
                <h2 class="text-lg font-extrabold text-navy">Passer mon évaluation</h2>
                <p class="text-sm leading-snug text-muted">Saisissez le code personnel que votre formateur vous a communiqué. Il détermine votre type d'évaluation (normale ou approfondie) et ne peut être utilisé qu'une seule fois.</p>
                <div class="flex flex-col gap-1.5">
                    <label for="f-code" class="label">Code personnel</label>
                    <input id="f-code" name="code" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="40" required
                           placeholder="XXXXX-XXXXX" class="input font-mono tracking-widest">
                    @error('code')<div role="alert" class="field-err">{{ $message }}</div>@enderror
                </div>
                <button type="submit" class="btn-primary min-h-[56px] text-lg">Commencer l'évaluation</button>
            </form>

            <div class="flex items-center gap-3 text-xs font-semibold uppercase tracking-wide text-muted">
                <span class="h-px flex-1 bg-line"></span>ou<span class="h-px flex-1 bg-line"></span>
            </div>

            {{-- Entraînement : libre --}}
            <form method="POST" action="{{ route('training.start') }}" class="flex flex-col gap-3">
                @csrf
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-lg font-extrabold text-navy">S'entraîner</h2>
                    <span class="flex gap-1.5 text-[13px] font-bold text-navy">
                        <span class="rounded-full bg-brand-soft px-2.5 py-1">{{ $training->questions() }} questions</span>
                        <span class="rounded-full bg-brand-soft px-2.5 py-1">{{ $durationLabel($training->durationMin()) }}</span>
                    </span>
                </div>
                <p class="text-sm leading-snug text-muted">{{ $training->description() }} Aucun code ni inscription : ce test ne compte pas comme une évaluation.</p>
                @error('training')<div role="alert" class="field-err">{{ $message }}</div>@enderror
                <button type="submit" class="btn-outline min-h-[52px] text-base">Commencer l'entraînement</button>
            </form>

            <div class="rounded-[10px] bg-[#f3f6fb] px-3.5 py-3 text-sm leading-normal text-muted">Le chronomètre démarre dès que vous commencez. Vous pourrez naviguer entre les questions et modifier vos réponses jusqu'à la validation finale. Questions à choix multiples : chaque bonne réponse cochée rapporte une part du point, chaque mauvaise réponse cochée en retire une part. Pendant un test, quitter la page (autre onglet ou application, écran verrouillé) est enregistré et visible du formateur.</div>
        </div>
    </div>
    <div class="flex flex-wrap items-center justify-center gap-x-5">
        <a href="{{ route('survey.enter') }}" class="p-2.5 text-sm text-muted underline">Rejoindre un sondage</a>
        @if ($showAdmin)<a href="{{ route('admin.login') }}" class="p-2.5 text-sm text-muted underline">Espace formateur</a>@endif
    </div>
</main>
@endsection
