@extends('layouts.admin')

@section('content')
@php
    $badge = fn (string $s) => match ($s) {
        'utilisee' => 'badge-ok', 'annulee' => 'badge-bad', default => 'badge-open',
    };
    $skipped = (array) session('skipped', []);
@endphp

<div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,420px),1fr))] items-start gap-4">
    <form method="POST" action="{{ route('admin.invitations.store') }}" class="panel flex flex-col gap-3.5 !p-5">
        @csrf
        <h2 class="text-lg font-extrabold text-navy">Nouvelle convocation</h2>
        <p class="text-[13px] leading-snug text-muted">Un code personnel à usage unique est généré. Communiquez-le au candidat : il suffit pour lancer son évaluation.</p>
        <div class="grid grid-cols-2 gap-3">
            <div class="flex flex-col gap-1.5">
                <label for="i-nom" class="label">Nom</label>
                <input id="i-nom" name="nom" maxlength="80" required value="{{ old('nom') }}" class="input-sm">
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="i-prenom" class="label">Prénom</label>
                <input id="i-prenom" name="prenom" maxlength="80" required value="{{ old('prenom') }}" class="input-sm">
            </div>
        </div>
        @error('nom')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        @error('prenom')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        <div class="flex flex-col gap-1.5">
            <label for="i-type" class="label">Type d'évaluation</label>
            <select id="i-type" name="type" required class="input-sm">
                @foreach ($types as $t)
                    <option value="{{ $t->value }}" @selected(old('type', 'normale') === $t->value)>{{ $t->label() }} — {{ $t->questions() }} questions · {{ $t->durationMin() }} min</option>
                @endforeach
            </select>
            @error('type')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <button class="btn-primary min-h-[48px]">Créer la convocation</button>
    </form>

    <form method="POST" action="{{ route('admin.invitations.batch') }}" class="panel flex flex-col gap-3.5 !p-5">
        @csrf
        <h2 class="text-lg font-extrabold text-navy">Créer plusieurs convocations</h2>
        <p class="text-[13px] leading-snug text-muted">Une ligne par candidat : <code>NOM;Prénom</code> (ou <code>NOM Prénom</code>). Même type d'évaluation pour tout le lot.</p>
        <textarea name="lines" rows="5" required placeholder="SIDIBE;Adama&#10;DIALLO;Fatou" class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white p-3 font-mono text-sm">{{ old('lines') }}</textarea>
        @error('lines')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        <div class="flex flex-wrap items-end gap-3">
            <div class="flex flex-[1_1_220px] flex-col gap-1.5">
                <label for="b-type" class="label">Type d'évaluation</label>
                <select id="b-type" name="type" required class="input-sm">
                    @foreach ($types as $t)<option value="{{ $t->value }}">{{ $t->label() }}</option>@endforeach
                </select>
            </div>
            <button class="btn-outline min-h-[46px]">Créer le lot</button>
        </div>
    </form>
</div>

@if ($skipped)
    <div role="alert" class="rounded-[14px] border border-warn bg-warn-soft p-4 text-sm text-warn-ink">
        <strong>Lignes non créées :</strong>
        <ul class="mt-1 list-disc pl-5">@foreach ($skipped as $s)<li>{{ $s }}</li>@endforeach</ul>
    </div>
@endif

<form method="GET" action="{{ route('admin.invitations') }}" class="panel flex flex-wrap items-end gap-3">
    <div class="flex flex-[2_1_240px] flex-col gap-1.5">
        <label for="f-q" class="text-[13px] font-bold text-[#334155]">Rechercher (nom, prénom ou code)</label>
        <input id="f-q" type="search" name="q" value="{{ $filters['q'] }}" class="input-sm">
    </div>
    <div class="flex flex-[1_1_180px] flex-col gap-1.5">
        <label for="f-status" class="text-[13px] font-bold text-[#334155]">Statut</label>
        <select id="f-status" name="status" class="input-sm">
            <option value="all">Tous</option>
            @foreach (\App\Models\Invitation::STATUS_LABELS as $v => $l)<option value="{{ $v }}" @selected($filters['status'] === $v)>{{ $l }}</option>@endforeach
        </select>
    </div>
    <div class="flex flex-[1_1_200px] flex-col gap-1.5">
        <label for="f-type" class="text-[13px] font-bold text-[#334155]">Type</label>
        <select id="f-type" name="type" class="input-sm">
            <option value="all">Tous</option>
            @foreach ($types as $t)<option value="{{ $t->value }}" @selected($filters['type'] === $t->value)>{{ $t->label() }}</option>@endforeach
        </select>
    </div>
    <button class="btn-primary min-h-[46px]">Filtrer</button>
    <a href="{{ route('admin.invitations') }}" class="btn min-h-[46px] border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand">Réinitialiser</a>
</form>

<div class="text-sm text-muted">{{ $invitations->total() }} convocation(s)</div>

<div class="overflow-x-auto rounded-[14px] border border-line bg-white">
    <table class="w-full min-w-[820px] border-collapse text-sm">
        <thead>
            <tr class="bg-[#f3f6fb] text-left text-[13px] font-extrabold text-navy">
                <th class="px-3 py-3">Candidat</th><th class="px-3 py-3">Type</th><th class="px-3 py-3">Code personnel</th>
                <th class="px-3 py-3">Statut</th><th class="px-3 py-3">Créée le</th><th class="px-3 py-3">Actions</th>
            </tr>
        </thead>
        <tbody>
        @forelse ($invitations as $i)
            @php $st = $i->status(); @endphp
            <tr class="border-b border-[#eef1f6] {{ in_array($i->id, $highlight, true) ? 'bg-[#eaf1fd]' : '' }}">
                <td class="px-3 py-2.5 font-bold">{{ $i->participant->prenom }} {{ $i->participant->nom }}</td>
                <td class="whitespace-nowrap px-3 py-2.5"><span class="chip">{{ $i->type->label() }}</span></td>
                <td class="px-3 py-2.5" x-data="{ copied: false }">
                    <span class="flex items-center gap-2">
                        <code class="rounded-md bg-[#f3f6fb] px-2 py-1 font-mono text-[15px] font-bold tracking-widest {{ $st === 'annulee' ? 'line-through opacity-50' : '' }}">{{ $i->code }}</code>
                        <button type="button" class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-brand"
                                @click="navigator.clipboard.writeText('{{ $i->code }}').then(() => { copied = true; setTimeout(() => copied = false, 1500) })"
                                x-text="copied ? 'Copié ✓' : 'Copier'">Copier</button>
                    </span>
                </td>
                <td class="px-3 py-2.5"><span class="{{ $badge($st) }}">{{ $i->statusLabel() }}</span></td>
                <td class="whitespace-nowrap px-3 py-2.5">{{ $i->created_at->format('d/m/Y H:i') }}</td>
                <td class="px-3 py-2">
                    <div class="flex flex-wrap gap-1.5">
                        @if ($i->attempt)
                            <a href="{{ route('admin.results.show', $i->attempt) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">Résultat</a>
                        @endif
                        @if (in_array($st, ['en_attente', 'en_cours'], true))
                            <form method="POST" action="{{ route('admin.invitations.revoke', $i) }}" onsubmit="return confirm('Annuler cette convocation ? Le code ne fonctionnera plus.')">@csrf
                                <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad">Annuler</button>
                            </form>
                        @endif
                        @if (! $i->attempt)
                            <form method="POST" action="{{ route('admin.invitations.destroy', $i) }}" onsubmit="return confirm('Supprimer définitivement cette convocation ?')">@csrf @method('DELETE')
                                <button class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-muted">Supprimer</button>
                            </form>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="px-4 py-8 text-center text-[15px] text-muted">Aucune convocation. Créez-en une ci-dessus pour permettre à un candidat de passer son évaluation.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $invitations->links() }}
@endsection
