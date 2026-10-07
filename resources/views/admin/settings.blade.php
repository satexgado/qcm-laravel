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
        <p class="text-[13px] leading-normal text-muted">Chaque type de test a ses propres paramètres. {{ $activeCount }} question(s) active(s) dans la banque (maximum possible par test).</p>
        @foreach ($types as $t)
            <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
                <legend class="px-1.5 text-base font-extrabold text-navy">{{ $t->label() }}</legend>
                <div class="grid grid-cols-3 gap-3">
                    @foreach ([['questions', 'Questions', 1, max(1, $activeCount), $t->questions()], ['duration', 'Durée (min)', 1, 300, $t->durationMin()], ['threshold', 'Seuil (%)', 0, 100, $t->threshold()]] as [$p, $lab, $min, $max, $val])
                        <div class="flex flex-col gap-1.5">
                            <label for="s-{{ $t->value }}-{{ $p }}" class="text-[13px] font-semibold">{{ $lab }}</label>
                            <input id="s-{{ $t->value }}-{{ $p }}" name="types[{{ $t->value }}][{{ $p }}]" type="number" min="{{ $min }}" max="{{ $max }}" required
                                   value="{{ old("types.{$t->value}.{$p}", $val) }}" class="input-sm">
                            @error("types.{$t->value}.{$p}")<div role="alert" class="field-err">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                </div>
            </fieldset>
        @endforeach        <div class="flex flex-col gap-1.5">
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
