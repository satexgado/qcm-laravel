@extends('layouts.admin')

@section('content')
<script>
    // Tableau de bord en direct : interroge /admin/live/data toutes les 5 s (lecture seule) et affiche l'état de chaque test en cours.
    window.liveBoard = function (initial) {
        return {
            d: initial, q: '', sort: 'remaining', dir: 1, error: false, toast: '', _t: null,
            init() { setInterval(() => this.load(), 5000); },
            async load() {
                try {
                    const r = await fetch(@js(route('admin.live.data')), { headers: { Accept: 'application/json' }, cache: 'no-store' });
                    if (r.status === 401 || r.status === 419) { window.location.reload(); return; }
                    this.d = await r.json(); this.error = false;
                } catch (e) { this.error = true; }
            },
            get rows() {
                const q = this.q.trim().toLowerCase();
                const k = this.sort;
                return this.d.open.filter((r) => !q || r.name.toLowerCase().includes(q)).sort((a, b) => {
                    const x = k === 'name' ? a.name.toLowerCase() : k === 'progress' ? a.answered / Math.max(1, a.total) : a[k];
                    const y = k === 'name' ? b.name.toLowerCase() : k === 'progress' ? b.answered / Math.max(1, b.total) : b[k];
                    return (x > y ? 1 : x < y ? -1 : 0) * this.dir;
                });
            },
            by(k) { this.dir = this.sort === k ? -this.dir : 1; this.sort = k; },
            arrow(k) { return this.sort === k ? (this.dir > 0 ? ' ▲' : ' ▼') : ''; },
            clock(s) { return String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0'); },
            tone(r) { return r.remaining <= 60 ? 'bg-bad text-white' : r.remaining <= 600 ? 'bg-[#f59e0b] text-[#1f1300]' : 'bg-[#eef1f6] text-navy'; },
            label(r) { return r.status === 'online' ? 'En ligne' : r.status === 'stale' ? 'Instable' : 'Déconnecté'; },
            dot(r) { return r.status === 'online' ? 'bg-ok' : r.status === 'stale' ? 'bg-[#f59e0b]' : 'bg-bad'; },
            pct(r) { return Math.round(r.answered / Math.max(1, r.total) * 100); },
            async addTime(r, m) {
                const token = document.querySelector('meta[name=csrf-token]').content;
                await fetch('/admin/results/' + r.id + '/time', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': token }, body: new URLSearchParams({ minutes: m }) });
                this.toast = m + ' min ajoutée(s) à ' + r.name; clearTimeout(this._t); this._t = setTimeout(() => (this.toast = ''), 4000);
                this.load();
            },
        };
    };
</script>

<div x-data="liveBoard(@js($snapshot))" class="flex flex-col gap-4">
    @include('admin._session-controls')

    <div role="status" x-show="error" x-cloak class="rounded-[10px] bg-bad-soft px-4 py-2 text-sm font-semibold text-bad-ink">Actualisation impossible pour le moment : nouvel essai dans quelques secondes…</div>
    <div role="status" x-show="toast" x-cloak x-text="toast" class="rounded-[10px] bg-brand-soft px-4 py-2 text-sm font-semibold text-navy"></div>

    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-3 lg:grid-cols-6">
        <div class="rounded-[12px] bg-[#eef1f6] px-3 py-2.5"><div class="text-2xl font-extrabold tabular-nums text-navy" x-text="d.cards.open"></div><div class="text-[13px] font-bold">Tests en cours</div></div>
        <div class="rounded-[12px] bg-ok-soft px-3 py-2.5"><div class="text-2xl font-extrabold tabular-nums text-ok-ink" x-text="d.cards.online"></div><div class="text-[13px] font-bold text-ok-ink">En ligne</div></div>
        <div class="rounded-[12px] bg-warn-soft px-3 py-2.5"><div class="text-2xl font-extrabold tabular-nums text-warn-ink" x-text="d.cards.stale"></div><div class="text-[13px] font-bold text-warn-ink">Instables</div></div>
        <div class="rounded-[12px] bg-bad-soft px-3 py-2.5"><div class="text-2xl font-extrabold tabular-nums text-bad-ink" x-text="d.cards.offline"></div><div class="text-[13px] font-bold text-bad-ink">Déconnectés</div></div>
        <div class="rounded-[12px] bg-brand-soft px-3 py-2.5"><div class="text-2xl font-extrabold tabular-nums text-navy"><span x-text="d.cards.avgProgress"></span> %</div><div class="text-[13px] font-bold text-navy">Progression moyenne</div></div>
        <div class="rounded-[12px] bg-[#eef1f6] px-3 py-2.5"><div class="text-2xl font-extrabold tabular-nums text-navy" x-text="d.cards.doneToday"></div><div class="text-[13px] font-bold">Terminés aujourd'hui</div></div>
    </div>

    <div class="panel flex flex-wrap items-center gap-3 !p-3">
        <input type="search" x-model="q" placeholder="Rechercher un candidat…" class="input-sm min-w-0 flex-[1_1_220px]" aria-label="Rechercher un candidat">
        <span class="text-sm text-muted"><span x-text="rows.length"></span> affiché(s) · actualisation automatique toutes les 5 s</span>
        <span x-show="d.cards.leaving > 0" x-cloak class="rounded-full bg-warn-soft px-2.5 py-1 text-xs font-extrabold text-warn-ink">⚠ <span x-text="d.cards.leaving"></span> hors de la page en ce moment</span>
    </div>

    <div class="overflow-x-auto rounded-[14px] border border-line bg-white">
        <table class="w-full min-w-[900px] border-collapse text-sm">
            <thead>
                <tr class="bg-[#f3f6fb] text-left text-[13px] font-extrabold text-navy">
                    <th class="cursor-pointer select-none px-3 py-3" @click="by('name')">Candidat<span x-text="arrow('name')"></span></th>
                    <th class="px-3 py-3">Test</th>
                    <th class="cursor-pointer select-none px-3 py-3" @click="by('remaining')">Temps restant<span x-text="arrow('remaining')"></span></th>
                    <th class="cursor-pointer select-none px-3 py-3" @click="by('progress')">Progression<span x-text="arrow('progress')"></span></th>
                    <th class="px-3 py-3">À revoir</th>
                    <th class="cursor-pointer select-none px-3 py-3" @click="by('leaves')">Sorties<span x-text="arrow('leaves')"></span></th>
                    <th class="px-3 py-3">Connexion</th>
                    <th class="px-3 py-3">Actions</th>
                </tr>
            </thead>
            <tbody>
                <template x-for="r in rows" :key="r.id">
                    <tr class="border-b border-[#eef1f6]">
                        <td class="px-3 py-2.5 font-bold"><span x-text="r.name"></span><span x-show="r.extra > 0" class="ml-1.5 chip" x-text="'+' + r.extra + ' min'"></span></td>
                        <td class="whitespace-nowrap px-3 py-2.5"><span class="chip" x-text="r.typeLabel"></span></td>
                        <td class="px-3 py-2.5"><span class="rounded-md px-2 py-0.5 font-mono text-[15px] font-bold tabular-nums" :class="tone(r)" x-text="clock(r.remaining)"></span></td>
                        <td class="px-3 py-2.5">
                            <div class="flex items-center gap-2"><div class="h-2.5 w-24 overflow-hidden rounded-full bg-[#e5eaf2]"><div class="h-full rounded-full bg-brand" :style="{ width: pct(r) + '%' }"></div></div><span class="text-[13px] tabular-nums" x-text="r.answered + ' / ' + r.total"></span></div>
                        </td>
                        <td class="px-3 py-2.5 tabular-nums" x-text="r.flagged || '—'"></td>
                        <td class="whitespace-nowrap px-3 py-2.5">
                            <span x-show="r.awayNow" class="rounded-full bg-warn-soft px-2 py-0.5 text-xs font-extrabold text-warn-ink">hors de la page</span>
                            <span x-show="!r.awayNow && r.leaves > 0" class="text-[13px] font-bold text-warn-ink" x-text="'⚠ ' + r.leaves + ' (' + r.away + ' s)'"></span>
                            <span x-show="!r.awayNow && r.leaves === 0" class="text-muted">0</span>
                        </td>
                        <td class="whitespace-nowrap px-3 py-2.5"><span class="mr-1.5 inline-block size-2.5 rounded-full" :class="dot(r)"></span><span x-text="label(r)"></span><span class="text-[12px] text-muted" x-show="r.seenAgo !== null" x-text="' · il y a ' + r.seenAgo + ' s'"></span></td>
                        <td class="px-3 py-2">
                            <div class="flex flex-wrap gap-1.5">
                                <button type="button" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" @click="addTime(r, 5)">+5 min</button>
                                <a :href="r.url" class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-brand no-underline">Détail</a>
                            </div>
                        </td>
                    </tr>
                </template>
                <tr x-show="rows.length === 0"><td colspan="8" class="px-4 py-8 text-center text-[15px] text-muted">Aucun test en cours.</td></tr>
            </tbody>
        </table>
    </div>

    <div class="panel flex flex-col gap-2 !p-4">
        <h2 class="text-base font-extrabold text-navy">Derniers tests terminés</h2>
        <template x-for="f in d.finished" :key="f.id">
            <a :href="f.url" class="flex flex-wrap items-center gap-3 border-t border-[#eef1f6] py-2 text-sm text-ink no-underline">
                <span class="w-12 text-muted" x-text="f.at"></span>
                <strong class="min-w-0 flex-[1_1_180px]" x-text="f.name"></strong>
                <span class="chip" x-text="f.typeLabel"></span>
                <span class="tabular-nums" x-text="f.score + ' / ' + f.total + ' · ' + f.pct + ' %'"></span>
                <span class="rounded-full px-2.5 py-0.5 text-xs font-extrabold" :class="f.admis ? 'bg-ok-soft text-ok-ink' : 'bg-bad-soft text-bad-ink'" x-text="f.admis ? 'Admis' : 'Non admis'"></span>
                <span x-show="f.leaves > 0" class="text-[13px] font-bold text-warn-ink" x-text="'⚠ ' + f.leaves"></span>
            </a>
        </template>
        <p x-show="d.finished.length === 0" class="text-sm text-muted">Aucun test terminé pour l'instant.</p>
    </div>
</div>
@endsection
