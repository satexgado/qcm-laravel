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
        <form method="POST" action="{{ route('start') }}" class="flex flex-col gap-[18px] p-7">
            @csrf
            <fieldset class="flex flex-col gap-2.5">
                <legend class="label mb-1">Type de test</legend>
                @foreach ($types as $t)
                    <label class="block cursor-pointer">
                        <input type="radio" name="type" value="{{ $t->value }}" required @checked(old('type') === $t->value) class="peer sr-only">
                        <div class="flex flex-col gap-1.5 rounded-xl border-2 border-[#c5cfdf] bg-white p-4 transition-colors hover:border-brand peer-checked:border-brand peer-checked:bg-[#eaf1fd] peer-focus-visible:outline-3 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-[#2563eb]">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-[17px] font-extrabold text-navy">{{ $t->label() }}</span>
                                <span class="flex gap-1.5 text-[13px] font-bold text-navy">
                                    <span class="rounded-full bg-brand-soft px-2.5 py-1">{{ $t->questions() }} questions</span>
                                    <span class="rounded-full bg-brand-soft px-2.5 py-1">{{ $durationLabel($t->durationMin()) }}</span>
                                </span>
                            </div>
                            <span class="text-sm leading-snug text-muted">{{ $t->description() }}</span>
                        </div>
                    </label>
                @endforeach
                @error('type')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </fieldset>

            @foreach ([['nom', 'Nom', 'family-name'], ['prenom', 'Prénom', 'given-name'], ['code', "Code d'accès", 'off']] as [$f, $lab, $ac])
                <div class="flex flex-col gap-1.5">
                    <label for="f-{{ $f }}" class="label">{{ $lab }}</label>
                    <input id="f-{{ $f }}" name="{{ $f }}" autocomplete="{{ $ac }}" maxlength="100" required
                           value="{{ $f === 'code' ? '' : old($f) }}" class="input">
                    @error($f)<div role="alert" class="field-err">{{ $message }}</div>@enderror
                </div>
            @endforeach
            <div class="rounded-[10px] bg-[#f3f6fb] px-3.5 py-3 text-sm leading-normal text-muted">Le chronomètre démarre dès que vous commencez. Vous pourrez naviguer entre les questions et modifier vos réponses jusqu'à la validation finale.</div>
            <button type="submit" class="btn-primary min-h-[56px] text-lg">Commencer le test</button>
        </form>
    </div>
    <a href="{{ route('admin.login') }}" class="p-2.5 text-sm text-muted underline">Espace formateur</a>
</main>
@endsection
