@extends('layouts.app')

@section('title', 'Rejoindre un sondage')

@section('body')
<main class="flex flex-1 flex-col items-center justify-center gap-4 px-4 py-8">
    <div class="card w-full max-w-[520px] overflow-hidden">
        <div class="flex flex-col gap-1.5 bg-navy px-7 pb-6 pt-7 text-white">
            <div class="text-[13px] font-semibold uppercase tracking-[0.08em] text-[#c9d6ee]">{{ \App\Models\Setting::get('title') }}</div>
            <h1 class="text-[26px] font-extrabold leading-tight">Rejoindre un sondage</h1>
        </div>
        <form method="POST" action="{{ route('survey.lookup') }}" class="flex flex-col gap-3 p-7">
            @csrf
            <p class="text-sm leading-snug text-muted">Saisissez le code affiché à l'écran, ou scannez le QR code.</p>
            <div class="flex flex-col gap-1.5">
                <label for="s-code" class="label">Code du sondage</label>
                <input id="s-code" name="code" value="{{ old('code') }}" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="12" required
                       placeholder="ABC234" class="input text-center font-mono text-2xl tracking-[0.3em]">
                @error('code')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </div>
            <button type="submit" class="btn-primary min-h-[56px] text-lg">Rejoindre</button>
        </form>
    </div>
    <a href="{{ route('home') }}" class="p-2.5 text-sm text-muted underline">Retour à l'accueil</a>
</main>
@endsection
