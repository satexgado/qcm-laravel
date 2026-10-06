@extends('layouts.admin')

@section('content')
<div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,380px),1fr))] items-start gap-4">
    <form method="POST" action="{{ route('admin.settings.update') }}" class="panel flex flex-col gap-4 !p-5">
        @csrf
        <h2 class="text-lg font-extrabold text-navy">Paramètres du QCM</h2>
        <div class="flex flex-col gap-1.5">
            <label for="s-title" class="label">Titre</label>
            <input id="s-title" name="title" maxlength="120" required value="{{ old('title', $title) }}" class="input">
            @error('title')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="s-th" class="label">Seuil de réussite (%)</label>
            <input id="s-th" name="threshold" type="number" min="0" max="100" required value="{{ old('threshold', $threshold) }}" class="input">
            @error('threshold')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="s-du" class="label">Durée du QCM (minutes)</label>
            <input id="s-du" name="duration_min" type="number" min="1" max="300" required value="{{ old('duration_min', $duration) }}" class="input">
            @error('duration_min')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="s-nq" class="label">Nombre de questions par tentative</label>
            <input id="s-nq" name="questions_count" type="number" min="1" max="{{ max(1, $activeCount) }}" required value="{{ old('questions_count', $questionsCount) }}" class="input">
            <div class="text-[13px] text-muted">{{ $activeCount }} question(s) active(s) dans la banque.</div>
            @error('questions_count')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="s-code" class="label">Code d'accès des candidats</label>
            <input id="s-code" name="access_code" autocomplete="off" placeholder="{{ $hasCode ? 'Laisser vide pour conserver le code actuel' : 'Aucun code défini : saisissez-en un' }}" class="input">
            @error('access_code')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            @unless ($hasCode)<div role="alert" class="field-err">Aucun code d'accès n'est défini : personne ne peut démarrer le QCM.</div>@endunless
        </div>
        <p class="text-[13px] leading-normal text-muted">Les nouveaux réglages s'appliquent aux tentatives démarrées après l'enregistrement.</p>
        <button type="submit" class="btn-primary min-h-[52px] text-base">Enregistrer</button>
    </form>

    <div class="panel flex flex-col gap-3.5 !p-5">
        <h2 class="text-lg font-extrabold text-navy">Logo du PDF</h2>
        @if ($logo)
            <div class="flex h-[110px] items-center justify-center rounded-[10px] border border-line bg-white p-2.5">
                <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($logo) }}" alt="Logo actuel" class="max-h-[90px] max-w-full object-contain">
            </div>
        @else
            <div class="flex h-[110px] items-center justify-center rounded-[10px] border-2 border-dashed border-[#c5cfdf] font-mono text-[13px] text-muted">emplacement logo</div>
        @endif
        <form method="POST" action="{{ route('admin.settings.logo') }}" enctype="multipart/form-data" class="flex flex-col gap-2.5">
            @csrf
            <label for="s-logo" class="label">Importer une image (PNG ou JPG)</label>
            <input id="s-logo" name="logo" type="file" accept="image/png,image/jpeg" required class="text-[15px]">
            @error('logo')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            <button class="btn-outline">Enregistrer le logo</button>
        </form>
        @if ($logo)
            <form method="POST" action="{{ route('admin.settings.logo.remove') }}">@csrf @method('DELETE')
                <button class="btn min-h-11 w-full rounded-[10px] border-[1.5px] border-bad bg-white text-sm text-bad">Retirer le logo</button>
            </form>
        @endif
    </div>
</div>
@endsection
