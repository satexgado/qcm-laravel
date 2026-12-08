@extends('layouts.admin')

@section('content')
@php
    $badge = fn (string $s) => match ($s) {
        'utilisee' => 'badge-ok', 'annulee' => 'badge-bad', default => 'badge-open',
    };
    $skipped = (array) session('skipped', []);
@endphp

<div class="contents" x-data="{ open: false, d: null, err: null,
        async show(url) { this.open = true; this.d = null; this.err = null;
            try { const r = await fetch(url, { headers: { Accept: 'application/json' } }); if (!r.ok) throw new Error(); this.d = await r.json(); }
            catch (e) { this.err = 'Impossible de charger le QR code.'; } } }">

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

<div class="flex flex-wrap items-center justify-between gap-2 text-sm text-muted">
    <span>{{ $invitations->total() }} convocation(s)</span>
    <a href="{{ route('admin.invitations.cards', array_filter(['q' => $filters['q'], 'type' => $filters['type'] !== 'all' ? $filters['type'] : null])) }}" target="_blank" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">Imprimer les cartes QR (convocations en attente)</a>
</div>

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
                        @if (in_array($st, ['en_attente', 'en_cours'], true))
                            <button type="button" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" @click="show('{{ route('admin.invitations.qr', $i) }}')">QR</button>
                        @endif
                        @if ($i->attempt)
                            <a href="{{ route('admin.results.show', $i->attempt) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">Résultat</a>
                        @endif
                        @if (in_array($st, ['en_attente', 'en_cours'], true))
                            <form method="POST" action="{{ route('admin.invitations.revoke', $i) }}" onsubmit="return confirm('Annuler cette convocation ? Le code ne fonctionnera plus.')">@csrf
                                <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad">Annuler</button>
                            </form>
                        @endif
                        @include('admin._rename-participant', ['participant' => $i->participant])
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

{{-- Fenêtre QR (styles en ligne : aucune nouvelle classe Tailwind à compiler) --}}
<style>
    .qr-box { width: min(260px, 38vh); min-width: 200px; max-width: 100%; }
    .qr-box svg { display: block; width: 100%; height: auto; }   {{-- le SVG est généré en 360 px fixes : on le met à l'échelle --}}
</style>
<div x-show="open" x-cloak @keydown.escape.window="open = false" @click.self="open = false" role="dialog" aria-modal="true" aria-label="QR code du participant"
     style="position:fixed;inset:0;z-index:60;background:rgba(15,31,61,.6);padding:16px">
  <div style="height:100%;display:flex;align-items:center;justify-content:center" @click.self="open = false">
    <div class="panel text-center" style="max-width:420px;width:100%;max-height:100%;display:flex;flex-direction:column;padding:0;overflow:hidden">
        {{-- Contenu défilant ; les boutons restent toujours visibles en bas --}}
        <div style="flex:1 1 auto;min-height:0;overflow-y:auto;padding:16px 16px 8px" class="flex flex-col items-center gap-2.5">
            <template x-if="err"><div role="alert" class="field-err" x-text="err"></div></template>
            <template x-if="!d && !err"><div class="text-muted">Chargement…</div></template>
            <template x-if="d">
                <div class="flex w-full flex-col items-center gap-2.5">
                    <div><div class="text-lg font-extrabold text-navy" x-text="d.name"></div><div class="text-sm text-muted" x-text="d.type"></div></div>
                    <div x-show="d.svg" x-html="d.svg" class="qr-box" aria-label="QR code personnel"></div>
                    <div x-show="!d.url" class="field-err">Aucun QR possible : adresse réseau du PC introuvable ou convocation terminée. Utilisez le code ci-dessous.</div>
                    <code class="rounded-md bg-[#f3f6fb] px-2 py-1 font-mono text-[17px] font-bold tracking-widest" x-text="d.code"></code>
                    <div class="break-all text-xs text-muted" x-show="d.url" x-text="d.url"></div>
                    <p class="text-xs leading-snug text-muted">Le QR contient l'adresse actuelle du PC. Si elle change, réimprimez : le code manuel reste valable.</p>
                </div>
            </template>
        </div>
        <div class="flex justify-center gap-2" style="flex:none;padding:10px 16px;border-top:1px solid #e5eaf2;background:#fff">
            <a x-show="d && d.url" :href="'{{ route('admin.invitations.cards') }}?ids=' + (d ? d.id : '')" target="_blank" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">Imprimer la carte</a>
            <button type="button" class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-muted" @click="open = false">Fermer</button>
        </div>
    </div>
  </div>
</div>
</div>
@endsection
