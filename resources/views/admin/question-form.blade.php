@extends('layouts.admin')

@section('content')
<div class="mx-auto flex w-full max-w-[860px] flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xl font-extrabold text-navy">{{ $q ? 'Modifier la question '.$q->code : 'Nouvelle question' }}</h2>
        <a href="{{ route('admin.bank', $q ? ['q' => $q->code] : []) }}" class="btn min-h-11 border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand no-underline">← Retour à la banque</a>
    </div>

    @include('admin._question-editor', ['q' => $q, 'd' => $d, 'themes' => $themes, 'asked' => $asked, 'open' => $open, 'problems' => $problems, 'mode' => 'page'])

    @if ($q)
        <form method="POST" action="{{ route('admin.bank.archive') }}" class="panel flex flex-wrap items-center justify-between gap-3 !p-4">
            @csrf <input type="hidden" name="ids[]" value="{{ $q->id }}">
            @if ($q->isArchived()) <input type="hidden" name="restore" value="1"> <input type="hidden" name="q" value="{{ $q->code }}"> @endif
            <p class="min-w-0 flex-[1_1_300px] text-sm leading-snug text-muted">
                @if ($q->isArchived()) Cette question est archivée. La restaurer la remet dans la banque, <strong>désactivée</strong>.
                @else Archiver la retire de la banque et du tirage, sans toucher à l'historique des candidats. Elle reste restaurable. @endif
            </p>
            <button class="btn btn-sm border-[1.5px] border-brand bg-white text-brand">{{ $q->isArchived() ? 'Restaurer' : 'Archiver' }}</button>
        </form>
        <form method="POST" action="{{ route('admin.bank.destroy', $q) }}" class="panel flex flex-wrap items-center justify-between gap-3 !p-4"
              onsubmit="return confirm('Supprimer définitivement la question {{ $q->code }} ?')">
            @csrf @method('DELETE')
            <p class="min-w-0 flex-[1_1_300px] text-sm leading-snug text-muted">
                @if ($asked > 0) Cette question a déjà été posée : elle ne peut pas être supprimée (cela effacerait l'historique des candidats). Vous pouvez l'<strong>archiver</strong> ci-dessus.
                @else Cette question n'a jamais été posée : elle peut être supprimée. @endif
            </p>
            <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" @disabled($asked > 0)>Supprimer</button>
        </form>
    @endif
</div>
@endsection
