{{-- Bouton « Modifier le nom » + mini-formulaire. Attend $participant. Les erreurs de validation s'affichent ici (le layout n'en montre pas). --}}
@php $mine = (int) old('rename_id') === $participant->id; @endphp
<details class="relative" @if ($mine && $errors->any()) open @endif>
    <summary class="btn btn-sm cursor-pointer list-none border-[1.5px] border-[#c5cfdf] bg-white text-muted" title="Corriger le nom ou le prénom">✎ Nom</summary>
    <form method="POST" action="{{ route('admin.participants.update', $participant) }}"
          class="fixed left-1/2 top-1/4 z-50 flex w-[min(20rem,calc(100vw-2rem))] -translate-x-1/2 flex-col gap-2 rounded-xl border border-line bg-white p-4 text-left shadow-2xl">
        @csrf @method('PUT')
        <input type="hidden" name="rename_id" value="{{ $participant->id }}">
        <label class="text-[13px] font-bold text-[#334155]">Nom
            <input name="nom" value="{{ $mine ? old('nom') : $participant->nom }}" maxlength="80" required class="mt-1 w-full rounded-lg border-[1.5px] border-[#c5cfdf] px-2.5 py-1.5 text-[15px] font-normal">
        </label>
        <label class="text-[13px] font-bold text-[#334155]">Prénom
            <input name="prenom" value="{{ $mine ? old('prenom') : $participant->prenom }}" maxlength="80" required class="mt-1 w-full rounded-lg border-[1.5px] border-[#c5cfdf] px-2.5 py-1.5 text-[15px] font-normal">
        </label>
        @if ($mine && $errors->any())
            <p class="text-[13px] font-semibold text-bad" role="alert">{{ $errors->first() }}</p>
        @endif
        <div class="flex gap-2">
            <button class="btn btn-sm flex-1 bg-brand text-white">Enregistrer</button>
            <button type="button" class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-muted" onclick="this.closest('details').open = false">Annuler</button>
        </div>
    </form>
</details>
