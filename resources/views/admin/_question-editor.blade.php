{{-- Formulaire de question, partagé par la page « Modifier » ($mode = page) et le volet de la banque ($mode = panel).
     Variables : $q (null = nouvelle), $d, $themes, $asked, $open, $problems, $mode --}}
@php
    $isPanel = $mode === 'panel';
    $archived = $q?->isArchived() ?? false;
@endphp
<div @if ($isPanel) data-quick-panel @endif class="flex flex-col gap-4">
    @if ($problems)
        <div role="alert" tabindex="-1" data-problems class="rounded-[12px] border border-bad bg-bad-soft p-4 text-sm text-bad-ink">
            <strong>La question n'a pas été enregistrée :</strong>
            <ul class="mt-1 list-disc pl-5">@foreach ($problems as $p)<li>{{ $p }}</li>@endforeach</ul>
        </div>
    @endif

    @if ($archived)
        <div role="status" class="rounded-[10px] border border-warn bg-warn-soft px-3.5 py-3 text-sm leading-snug text-warn-ink">
            Cette question est <strong>archivée</strong> : elle n'est plus dans la banque ni dans le tirage. Vous pouvez corriger son texte ; pour la remettre en service, restaurez-la depuis l'onglet « Archivées ».
        </div>
    @endif

    <form method="POST" action="{{ $q ? route('admin.bank.update', $q) : route('admin.bank.store') }}"
          class="{{ $isPanel ? 'flex flex-col gap-4' : 'panel flex flex-col gap-4 !p-5' }}"
          @if ($isPanel) @submit.prevent="saveQuick($event)" @input="quick.edited = true" @endif>
        @csrf
        @if ($q) @method('PUT') @endif
        @include('admin._question-fields', ['d' => $d, 'themes' => $themes, 'asked' => $asked, 'open' => $open, 'archived' => $archived, 'uid' => $isPanel ? 'qp' : 'q'])

        <div class="flex flex-wrap gap-2.5">
            <button data-action="save" class="btn-primary min-h-[48px] px-6" @if ($isPanel) :disabled="quick.saving" @endif>Enregistrer</button>
            @if ($isPanel)
                <button data-action="next" x-show="hasNext" class="btn min-h-[48px] border-[1.5px] border-brand bg-white px-5 text-brand" :disabled="quick.saving">Enregistrer et passer à la suivante</button>
                <button type="button" @click="closeQuick()" class="btn min-h-[48px] border-[1.5px] border-[#c5cfdf] bg-white px-6 text-brand">Annuler</button>
            @else
                <a href="{{ route('admin.bank', $q ? ['q' => $q->code] : []) }}" class="btn min-h-[48px] border-[1.5px] border-[#c5cfdf] bg-white px-6 text-brand no-underline">Annuler</a>
            @endif
        </div>

        @if ($q && $asked > 0 && ! $archived)
            <div class="flex flex-col gap-2 rounded-[10px] border border-line bg-[#f3f6fb] p-3.5">
                <p class="text-sm leading-snug text-[#334155]">
                    <strong>Besoin de changer le type ou de retirer une proposition ?</strong> Cette question a déjà été posée : enregistrez vos changements comme
                    <strong>nouvelle version</strong>. L'ancienne est archivée et ses anciens résultats restent tels quels.
                </p>
                <div>
                    <button data-action="replace" formaction="{{ route('admin.bank.replace', $q) }}" formmethod="post"
                            @if (! $isPanel) onclick="return confirm('Enregistrer comme nouvelle version et archiver {{ $q->code }} ?')" @endif
                            class="btn min-h-[42px] border-[1.5px] border-brand bg-white px-4 text-sm text-brand">Enregistrer comme nouvelle version</button>
                </div>
            </div>
        @endif
    </form>
</div>
