@extends('layouts.admin')

@section('content')
<div class="mx-auto flex w-full max-w-[860px] flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xl font-extrabold text-navy">{{ $q ? 'Modifier la question '.$q->code : 'Nouvelle question' }}</h2>
        <a href="{{ route('admin.bank', $q ? ['q' => $q->code] : []) }}" class="btn min-h-11 border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand no-underline">← Retour à la banque</a>
    </div>

    @if ($problems)
        <div role="alert" class="rounded-[12px] border border-bad bg-bad-soft p-4 text-sm text-bad-ink">
            <strong>La question n'a pas été enregistrée :</strong>
            <ul class="mt-1 list-disc pl-5">@foreach ($problems as $p)<li>{{ $p }}</li>@endforeach</ul>
        </div>
    @endif

    <form method="POST" action="{{ $q ? route('admin.bank.update', $q) : route('admin.bank.store') }}" class="panel flex flex-col gap-4 !p-5">
        @csrf
        @if ($q) @method('PUT') @endif
        @include('admin._question-fields', ['d' => $d, 'themes' => $themes, 'asked' => $asked, 'open' => $open, 'uid' => 'q'])
        <div class="flex flex-wrap gap-2.5">
            <button class="btn-primary min-h-[48px] px-6">Enregistrer</button>
            <a href="{{ route('admin.bank', $q ? ['q' => $q->code] : []) }}" class="btn min-h-[48px] border-[1.5px] border-[#c5cfdf] bg-white px-6 text-brand no-underline">Annuler</a>
        </div>
    </form>

    @if ($q)
        <form method="POST" action="{{ route('admin.bank.destroy', $q) }}" class="panel flex flex-wrap items-center justify-between gap-3 !p-4"
              onsubmit="return confirm('Supprimer définitivement la question {{ $q->code }} ?')">
            @csrf @method('DELETE')
            <p class="min-w-0 flex-[1_1_300px] text-sm leading-snug text-muted">
                @if ($asked > 0) Cette question a déjà été posée : elle ne peut pas être supprimée (cela effacerait l'historique des candidats). Vous pouvez la <strong>désactiver</strong> depuis la banque.
                @else Cette question n'a jamais été posée : elle peut être supprimée. @endif
            </p>
            <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" @disabled($asked > 0)>Supprimer</button>
        </form>
    @endif
</div>
@endsection
