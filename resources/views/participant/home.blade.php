@extends('layouts.app')

@php
    $dm = (int) \App\Models\Setting::get('duration_min');
    $durationLabel = $dm === 60 ? '1 heure' : ($dm % 60 === 0 ? ($dm / 60).' heures' : $dm.' minutes');
@endphp

@section('body')
<main class="flex flex-1 flex-col items-center justify-center gap-4 px-4 py-8">
    <div class="card w-full max-w-[540px] overflow-hidden">
        <div class="flex flex-col gap-[18px] bg-navy px-7 pb-6 pt-7 text-white">
            <div class="flex flex-col gap-1.5">
                <div class="text-[13px] font-semibold uppercase tracking-[0.08em] text-[#c9d6ee]">QCM d'évaluation</div>
                <h1 class="text-[28px] font-extrabold leading-tight">{{ \App\Models\Setting::get('title') }}</h1>
            </div>
            <div class="flex flex-wrap gap-2 text-sm font-semibold">
                <span class="rounded-full bg-white/10 px-3 py-[7px]">{{ \App\Models\Setting::questionsCount() }} questions</span>
                <span class="rounded-full bg-white/10 px-3 py-[7px]">Durée : {{ $durationLabel }}</span>
                <span class="rounded-full bg-white/10 px-3 py-[7px]">Une seule tentative</span>
            </div>
        </div>
        <form method="POST" action="{{ route('start') }}" class="flex flex-col gap-[18px] p-7">
            @csrf
            @foreach ([['nom', 'Nom', 'family-name'], ['prenom', 'Prénom', 'given-name'], ['code', "Code d'accès", 'off']] as [$f, $lab, $ac])
                <div class="flex flex-col gap-1.5">
                    <label for="f-{{ $f }}" class="label">{{ $lab }}</label>
                    <input id="f-{{ $f }}" name="{{ $f }}" autocomplete="{{ $ac }}" maxlength="100" required
                           value="{{ $f === 'code' ? '' : old($f) }}" class="input">
                    @error($f)<div role="alert" class="field-err">{{ $message }}</div>@enderror
                </div>
            @endforeach
            <div class="rounded-[10px] bg-[#f3f6fb] px-3.5 py-3 text-sm leading-normal text-muted">Le chronomètre démarre dès que vous commencez. Vous pourrez naviguer entre les questions et modifier vos réponses jusqu'à la validation finale.</div>
            <button type="submit" class="btn-primary min-h-[56px] text-lg">Commencer le QCM</button>
        </form>
    </div>
    <a href="{{ route('admin.login') }}" class="p-2.5 text-sm text-muted underline">Espace formateur</a>
</main>
@endsection
