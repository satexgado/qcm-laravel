@extends('layouts.admin')

@section('content')
<div class="flex flex-col gap-4">
    @if ($errors->has('survey'))<div role="alert" class="rounded-[10px] bg-bad-soft px-4 py-3 text-sm font-bold text-bad-ink">{{ $errors->first('survey') }}</div>@endif
    @if (session('status'))<div role="status" class="rounded-[10px] bg-brand-soft px-4 py-3 text-sm font-semibold text-navy">{{ session('status') }}</div>@endif

    <div class="panel flex flex-wrap items-end gap-3 !p-4">
        <form method="GET" class="flex flex-1 flex-wrap items-end gap-3">
            @if ($archived)<input type="hidden" name="archived" value="1">@endif
            <div class="flex min-w-[200px] flex-1 flex-col gap-1"><label for="s-q" class="text-[13px] font-bold text-muted">Rechercher</label><input id="s-q" name="q" value="{{ $filters['q'] }}" class="input-sm" placeholder="Titre du sondage"></div>
            <div class="flex flex-col gap-1"><label for="s-mode" class="text-[13px] font-bold text-muted">Type</label>
                <select id="s-mode" name="mode" class="input-sm"><option value="">Tous</option><option value="questionnaire" @selected($filters['mode'] === 'questionnaire')>Questionnaire</option><option value="direct" @selected($filters['mode'] === 'direct')>Session en direct</option></select></div>
            <div class="flex flex-col gap-1"><label for="s-st" class="text-[13px] font-bold text-muted">État</label>
                <select id="s-st" name="status" class="input-sm"><option value="">Tous</option><option value="brouillon" @selected($filters['status'] === 'brouillon')>Brouillon</option><option value="ouvert" @selected($filters['status'] === 'ouvert')>Ouvert</option><option value="ferme" @selected($filters['status'] === 'ferme')>Fermé</option></select></div>
            <button class="btn-outline btn-sm">Filtrer</button>
        </form>
        <a href="{{ route('admin.surveys', $archived ? [] : ['archived' => 1]) }}" class="btn-outline btn-sm">{{ $archived ? 'Voir les sondages actifs' : 'Archivés ('.$archivedCount.')' }}</a>
        <a href="{{ route('admin.surveys.create') }}" class="btn-primary min-h-[44px]">+ Nouveau sondage</a>
    </div>

    <div class="panel flex flex-col gap-3 !p-5">
        <h2 class="text-lg font-extrabold text-navy">{{ $archived ? 'Sondages archivés' : 'Sondages' }} ({{ $surveys->count() }})</h2>
        @if ($surveys->isEmpty())
            <p class="text-sm text-muted">{{ $archived ? 'Aucun sondage archivé.' : 'Aucun sondage pour le moment. Créez un questionnaire rapide, ou une session en direct avec questions du public.' }}</p>
        @else
        <div class="overflow-x-auto">
            <table class="w-full min-w-[820px] border-collapse text-sm">
                <thead><tr class="bg-[#f3f6fb] text-left text-[13px] font-extrabold text-navy"><th class="px-3 py-2.5">Sondage</th><th class="px-3 py-2.5">Code</th><th class="px-3 py-2.5">État</th><th class="px-3 py-2.5">Questions</th><th class="px-3 py-2.5">Participants</th><th class="px-3 py-2.5">Actions</th></tr></thead>
                <tbody>
                @foreach ($surveys as $s)
                    <tr class="border-b border-[#eef1f6] align-top">
                        <td class="px-3 py-2.5"><div class="font-bold">{{ $s->title }}</div><div class="text-[13px] text-muted">{{ $s->modeLabel() }}@if ($s->qa_enabled) · questions du public @endif · {{ $s->created_at?->format('d/m/Y') }}</div></td>
                        <td class="whitespace-nowrap px-3 py-2.5 font-mono font-bold tracking-widest">{{ $s->join_code }}</td>
                        <td class="px-3 py-2.5"><span class="{{ $s->status === 'ouvert' ? 'badge-ok' : ($s->status === 'ferme' ? 'badge-bad' : 'badge-open') }}">{{ $s->statusLabel() }}</span></td>
                        <td class="px-3 py-2.5">{{ $s->items_count }}</td>
                        <td class="px-3 py-2.5">{{ $s->respondents_count }}</td>
                        <td class="px-3 py-2">
                            <div class="flex flex-wrap items-start gap-1.5">
                                <a href="{{ route('admin.surveys.edit', $s) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand">Modifier</a>
                                <a href="{{ route('admin.surveys.results', $s) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand">Résultats</a>
                                @unless ($s->isArchived())
                                    @if ($s->isDirect())
                                        <a href="{{ route('admin.surveys.pilot', $s) }}" class="btn btn-sm bg-brand text-white">Piloter</a>
                                        <a href="{{ route('admin.surveys.screen', $s) }}" target="_blank" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand">Projeter</a>
                                    @else
                                        <form method="POST" action="{{ route('admin.surveys.status', $s) }}">@csrf
                                            <input type="hidden" name="action" value="{{ $s->status === 'ouvert' ? 'close' : 'open' }}">
                                            <button class="btn btn-sm {{ $s->status === 'ouvert' ? 'border-[1.5px] border-bad bg-white text-bad' : 'bg-ok text-white' }}">{{ $s->status === 'ouvert' ? 'Fermer' : ($s->status === 'ferme' ? 'Rouvrir' : 'Ouvrir') }}</button>
                                        </form>
                                    @endif
                                @endunless
                                <form method="POST" action="{{ route('admin.surveys.duplicate', $s) }}">@csrf<button class="btn btn-sm border-[1.5px] border-line bg-white text-ink">Dupliquer</button></form>
                                @if ($s->isArchived())
                                    <form method="POST" action="{{ route('admin.surveys.restore', $s) }}">@csrf<button class="btn btn-sm border-[1.5px] border-line bg-white text-ink">Restaurer</button></form>
                                @else
                                    <form method="POST" action="{{ route('admin.surveys.archive', $s) }}">@csrf<button class="btn btn-sm border-[1.5px] border-line bg-white text-ink">Archiver</button></form>
                                @endif
                                <details class="rounded-lg border border-line">
                                    <summary class="cursor-pointer select-none px-2.5 py-1.5 text-[13px] font-bold text-bad">Supprimer</summary>
                                    <form method="POST" action="{{ route('admin.surveys.destroy', $s) }}" class="flex flex-col gap-2 border-t border-line p-3">@csrf @method('DELETE')
                                        @if ($s->respondents_count > 0)
                                            <p class="max-w-[260px] text-[13px] text-muted">{{ $s->respondents_count }} participant(s) ont répondu. Une sauvegarde est faite avant. Tapez <b>SUPPRIMER</b> pour confirmer.</p>
                                            <input name="word" class="input-sm" autocomplete="off" placeholder="SUPPRIMER" aria-label="Taper SUPPRIMER pour confirmer">
                                        @else
                                            <p class="text-[13px] text-muted">Supprimer ce sondage vide ?</p>
                                        @endif
                                        <button class="btn btn-sm bg-bad text-white">Supprimer définitivement</button>
                                    </form>
                                </details>
                            </div>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @endif
    </div>

    <div class="panel flex flex-col gap-2 !p-5">
        <h2 class="text-lg font-extrabold text-navy">Mots masqués</h2>
        <p class="text-sm text-muted">Une question du public contenant l'un de ces mots est mise en attente de modération ; une réponse libre ou un mot du nuage qui en contient un est masqué. Un mot par ligne.</p>
        <form method="POST" action="{{ route('admin.surveys.words') }}" class="flex flex-col gap-2">@csrf
            <textarea name="words" rows="3" class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white px-3 py-2 text-base" aria-label="Mots masqués">{{ $banned }}</textarea>
            <div><button class="btn-primary btn-sm">Enregistrer</button></div>
        </form>
    </div>
</div>
@endsection
