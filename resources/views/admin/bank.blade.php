@extends('layouts.admin')

@section('content')
@php
    $typeLabels = \App\Models\Question::TYPE_LABELS;
    $hasFilters = collect($filters)->isNotEmpty();
    $archive = $vue === 'archive';
    $listed = $questions instanceof \Illuminate\Pagination\AbstractPaginator ? $questions->pluck('id')->all() : [];
    $hidden = fn () => collect($filters)->map(fn ($v, $k) => '<input type="hidden" name="'.e($k).'" value="'.e($v).'">')->implode('').'<input type="hidden" name="vue" value="'.e($vue).'">';
    $countColor = fn ($act, $tot) => $act === 0 ? 'text-bad-ink' : ($act === $tot ? 'text-ok-ink' : 'text-[#8a4b00]');
    $tabUrl = fn ($v) => route('admin.bank', $v === 'questions' ? [] : ['vue' => $v]);
    $tabs = ['questions' => ['Questions', $total], 'themes' => ['Thèmes', $themes->count()], 'archive' => ['Archivées', $archivedTotal]];
    $ghost = 'btn min-h-[42px] border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand';
@endphp

<div x-data="adminPage({ visibleIds: @js($listed), quickIds: @js($listed), openId: @js((int) request('edit')) })"
     @keydown.escape.window="impact.open ? closeImpact() : (quick.open && closeQuick())" class="flex flex-col gap-4">

    <div class="panel flex flex-wrap items-center gap-2.5">
        <a href="{{ route('admin.bank.create') }}" class="btn-primary min-h-[46px] no-underline">+ Nouvelle question</a>
        <a href="{{ route('admin.bank.import') }}" class="btn min-h-[46px] border-[1.5px] border-brand bg-white text-brand no-underline">Importer (Excel)</a>
        <a href="{{ route('admin.bank.export') }}" class="btn min-h-[46px] border-[1.5px] border-brand bg-white text-brand no-underline">Exporter la banque (Excel)</a>
        @if ($hasFilters && ! $archive && $vue === 'questions')
            <a href="{{ route('admin.bank.export', $filters + ['scope' => 'filtered']) }}" class="{{ $ghost }} min-h-[46px] no-underline">Exporter les {{ $matching }} affichées</a>
        @endif
    </div>

    <nav aria-label="Sections de la banque" class="flex flex-wrap gap-2">
        @foreach ($tabs as $v => [$label, $n])
            <a href="{{ $tabUrl($v) }}" @if ($vue === $v) aria-current="page" @endif
               class="btn min-h-[44px] border-[1.5px] px-4 text-sm no-underline {{ $vue === $v ? 'border-brand bg-brand text-white' : 'border-[#c5cfdf] bg-white text-brand' }}">{{ $label }} <span class="ml-1 tabular-nums opacity-80">{{ $n }}</span></a>
        @endforeach
    </nav>

    @if ($vue === 'themes')
        <div class="panel flex flex-col gap-1">
            <h2 class="mb-2 text-base font-extrabold text-navy">Par thème</h2>
            @foreach ($themes as $t)
                <div class="flex flex-col gap-2 border-t border-[#eef1f6] py-3" x-data="{ edit: false, merge: false }">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="min-w-0 flex-[1_1_220px] text-sm font-semibold leading-snug">{{ $t->name }}</span>
                        <span class="flex-none text-[13px] font-bold tabular-nums {{ $countColor($t->active_count, $t->total_count) }}" title="actives / questions">{{ $t->active_count }} / {{ $t->total_count }}</span>
                        @if ($t->archived_count)<span class="chip">{{ $t->archived_count }} archivée(s)</span>@endif
                        @if ($t->asked_count)<span class="chip" title="Des candidats ont déjà reçu des questions de ce thème">déjà posé</span>@endif
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ([1 => ['Activer', 'border-ok text-ok-ink'], 0 => ['Désactiver', 'border-bad text-bad-ink']] as $on => [$lab, $cls])
                            <form method="POST" action="{{ route('admin.bank.bulk') }}">@csrf
                                <input type="hidden" name="scope" value="theme"><input type="hidden" name="scope_theme" value="{{ $t->id }}"><input type="hidden" name="on" value="{{ $on }}">
                                <button class="btn btn-sm border-[1.5px] bg-white {{ $cls }}" aria-label="{{ $lab }} {{ $t->name }}"
                                        @disabled($on ? $t->active_count === $t->total_count : $t->active_count === 0)>{{ $lab }}</button>
                            </form>
                        @endforeach
                        <button type="button" @click="edit = !edit; merge = false" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" aria-label="Renommer {{ $t->name }}">Renommer</button>
                        <button type="button" @click="merge = !merge; edit = false" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" aria-label="Fusionner {{ $t->name }}">Fusionner…</button>
                        <form method="POST" action="{{ route('admin.bank.preview') }}">@csrf
                            <input type="hidden" name="action" value="delete_theme"><input type="hidden" name="theme_id" value="{{ $t->id }}"><input type="hidden" name="vue" value="themes">
                            <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad-ink" aria-label="Supprimer {{ $t->name }}">Supprimer…</button>
                        </form>
                    </div>
                    <form x-show="edit" x-cloak method="POST" action="{{ route('admin.bank.themes.rename', $t) }}" class="flex flex-wrap items-end gap-2">@csrf @method('PUT')
                        <input type="hidden" name="vue" value="themes">
                        <div class="flex flex-[1_1_260px] flex-col gap-1"><label for="rn-{{ $t->id }}" class="text-[13px] font-bold text-[#334155]">Nouveau nom</label>
                            <input id="rn-{{ $t->id }}" name="name" value="{{ $t->name }}" maxlength="300" required class="input-sm"></div>
                        <button class="btn-primary min-h-[42px] text-sm">Enregistrer</button>
                    </form>
                    <form x-show="merge" x-cloak method="POST" action="{{ route('admin.bank.preview') }}" class="flex flex-wrap items-end gap-2">@csrf
                        <input type="hidden" name="action" value="merge_theme"><input type="hidden" name="theme_id" value="{{ $t->id }}"><input type="hidden" name="vue" value="themes">
                        <div class="flex flex-[1_1_260px] flex-col gap-1"><label for="mg-{{ $t->id }}" class="text-[13px] font-bold text-[#334155]">Fusionner dans</label>
                            <select id="mg-{{ $t->id }}" name="target_id" required class="input-sm">
                                <option value="">Choisir le thème de destination</option>
                                @foreach ($themes->where('id', '!=', $t->id) as $o)<option value="{{ $o->id }}">{{ $o->name }}</option>@endforeach
                            </select></div>
                        <button class="btn min-h-[42px] border-[1.5px] border-brand bg-white text-sm text-brand">Voir l'aperçu</button>
                    </form>
                </div>
            @endforeach
        </div>
        <p class="text-[13px] leading-snug text-muted">Un thème dont des questions ont déjà été posées ne peut pas être supprimé (les résultats des candidats seraient perdus) : fusionnez-le dans un autre thème ou archivez ses questions.</p>
    @else
        <form method="GET" action="{{ route('admin.bank') }}" class="panel flex flex-wrap items-end gap-3">
            @if ($archive)<input type="hidden" name="vue" value="archive">@endif
            <div class="flex flex-[2_1_240px] flex-col gap-1.5">
                <label for="b-search" class="text-[13px] font-bold text-[#334155]">Rechercher</label>
                <input id="b-search" type="search" name="q" placeholder="Mot-clé ou identifiant (Q042)" value="{{ $filters['q'] ?? '' }}" class="input-sm">
            </div>
            <div class="flex flex-[1_1_220px] flex-col gap-1.5">
                <label for="b-theme" class="text-[13px] font-bold text-[#334155]">Thème</label>
                <select id="b-theme" name="theme" class="input-sm">
                    <option value="">Tous les thèmes</option>
                    @foreach ($themes as $t)<option value="{{ $t->id }}" @selected(($filters['theme'] ?? '') == $t->id)>{{ $t->name }}</option>@endforeach
                </select>
            </div>
            <div class="flex flex-[1_1_170px] flex-col gap-1.5">
                <label for="b-type" class="text-[13px] font-bold text-[#334155]">Type</label>
                <select id="b-type" name="type" class="input-sm">
                    <option value="">Tous les types</option>
                    @foreach ($typeLabels as $v => $l)<option value="{{ $v }}" @selected(($filters['type'] ?? '') === $v)>{{ $l }}</option>@endforeach
                </select>
            </div>
            @unless ($archive)
                <div class="flex flex-[1_1_160px] flex-col gap-1.5">
                    <label for="b-state" class="text-[13px] font-bold text-[#334155]">État</label>
                    <select id="b-state" name="state" class="input-sm">
                        <option value="">Toutes</option>
                        <option value="on" @selected(($filters['state'] ?? '') === 'on')>Actives</option>
                        <option value="off" @selected(($filters['state'] ?? '') === 'off')>Désactivées</option>
                    </select>
                </div>
            @endunless
            <button class="btn-primary min-h-[46px]">Filtrer</button>
            <a href="{{ $tabUrl($vue) }}" class="{{ $ghost }} min-h-[46px]">Réinitialiser</a>
        </form>

        @unless ($archive)
            <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,420px),1fr))] items-start gap-4">
                <div class="panel flex flex-col gap-1">
                    <h2 class="mb-2 text-base font-extrabold text-navy">Par type</h2>
                    @foreach ($typeLabels as $tv => $tl)
                        @php $tot = (int) ($typeCounts[$tv]->total ?? 0); $act = (int) ($typeCounts[$tv]->active ?? 0); @endphp
                        <div class="flex flex-wrap items-center gap-2 border-t border-[#eef1f6] py-2">
                            <span class="min-w-0 flex-[1_1_140px] text-sm">{{ $tl }}</span>
                            <span class="flex-none text-[13px] font-bold tabular-nums {{ $countColor($act, $tot) }}">{{ $act }} / {{ $tot }}</span>
                            <div class="flex flex-none gap-1.5">
                                @foreach ([1 => ['Activer', 'border-ok text-ok-ink'], 0 => ['Désactiver', 'border-bad text-bad-ink']] as $on => [$lab, $cls])
                                    <form method="POST" action="{{ route('admin.bank.bulk') }}">@csrf
                                        <input type="hidden" name="scope" value="type"><input type="hidden" name="scope_type" value="{{ $tv }}"><input type="hidden" name="on" value="{{ $on }}">
                                        <button class="btn btn-sm border-[1.5px] bg-white {{ $cls }}" aria-label="{{ $lab }} {{ $tl }}" @disabled($on ? $act === $tot : $act === 0)>{{ $lab }}</button>
                                    </form>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                </div>
                <div class="panel flex flex-col gap-2.5">
                    <h2 class="text-base font-extrabold text-navy">Toute la banque</h2>
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('admin.bank.bulk') }}" class="flex-[1_1_140px]">@csrf
                            <input type="hidden" name="scope" value="all"><input type="hidden" name="on" value="1">
                            <button class="btn w-full min-h-[42px] border-[1.5px] border-ok bg-white text-sm text-ok-ink">Tout activer</button>
                        </form>
                        @foreach ([0 => ['Désactiver les affichées', 'border-bad text-bad-ink'], 1 => ['Activer les affichées', 'border-ok text-ok-ink']] as $on => [$lab, $cls])
                            <form method="POST" action="{{ route('admin.bank.bulk') }}" class="flex-[1_1_140px]">@csrf
                                {!! $hidden() !!}<input type="hidden" name="scope" value="filtered"><input type="hidden" name="on" value="{{ $on }}">
                                <button class="btn w-full min-h-[42px] border-[1.5px] bg-white text-sm {{ $cls }}">{{ $lab }}</button>
                            </form>
                        @endforeach
                        @if ($hasFilters && $matching)
                            <form method="POST" action="{{ route('admin.bank.archive') }}" class="flex-[1_1_140px]" onsubmit="return confirm('Archiver les {{ $matching }} questions affichées ?')">@csrf
                                {!! $hidden() !!}<input type="hidden" name="scope" value="filtered">
                                <button class="btn w-full min-h-[42px] border-[1.5px] border-brand bg-white text-sm text-brand">Archiver les affichées</button>
                            </form>
                            <form method="POST" action="{{ route('admin.bank.preview') }}" class="flex-[1_1_140px]">@csrf
                                {!! $hidden() !!}<input type="hidden" name="scope" value="filtered"><input type="hidden" name="action" value="delete_questions">
                                <button class="btn w-full min-h-[42px] border-[1.5px] border-bad bg-white text-sm text-bad-ink">Supprimer les affichées…</button>
                            </form>
                        @endif
                    </div>
                    <p class="text-[13px] leading-snug text-muted">« Affichées » = les {{ $matching }} questions correspondant aux filtres ci-dessus (toutes pages). L'archivage et la suppression en masse n'apparaissent que lorsqu'un filtre est actif.</p>
                </div>
            </div>
        @endunless

        {{-- Barre de sélection (page courante) --}}
        <div class="sticky top-0 z-[5] flex flex-wrap items-center gap-2.5 rounded-[14px] border border-line bg-white px-4 py-2.5 shadow-[0_6px_16px_rgba(15,27,51,0.06)]">
            <label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm font-bold">
                <input type="checkbox" :checked="allSelected" @change="toggleAll()" class="size-[22px] cursor-pointer accent-brand">
                Tout sélectionner (page)
            </label>
            <span class="text-sm text-muted" x-text="selected.length ? selected.length + ' question(s) sélectionnée(s)' : 'Aucune sélection'"></span>
            <span class="flex-1"></span>
            @unless ($archive)
                @foreach ([1 => ['Activer la sélection', 'btn-ok'], 0 => ['Désactiver la sélection', 'btn-bad']] as $on => [$lab, $cls])
                    <form method="POST" action="{{ route('admin.bank.bulk') }}">@csrf
                        <input type="hidden" name="scope" value="selected"><input type="hidden" name="on" value="{{ $on }}">
                        <template x-for="id in selected" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                        <button class="{{ $cls }} min-h-[42px] text-sm" :disabled="!selected.length">{{ $lab }}</button>
                    </form>
                @endforeach
            @endunless
            {{-- Le reste des actions : un seul menu, pour garder la barre légère --}}
            <details class="relative">
                <summary class="{{ $ghost }} cursor-pointer list-none">Plus d'actions ▾</summary>
                <div class="absolute right-0 z-20 mt-1 flex w-72 max-w-[85vw] flex-col gap-2 rounded-[12px] border border-line bg-white p-3 shadow-[0_8px_20px_rgba(15,27,51,0.12)]">
            @unless ($archive)
                <form method="POST" action="{{ route('admin.bank.move') }}" class="flex flex-col gap-1.5">@csrf
                    {!! $hidden() !!}<input type="hidden" name="scope" value="selected">
                    <template x-for="id in selected" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                    <label for="mv-target" class="sr-only">Déplacer vers le thème</label>
                    <select id="mv-target" name="target_id" required class="input-sm w-full">
                        <option value="">Déplacer vers…</option>
                        @foreach ($themes as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach
                    </select>
                    <button class="{{ $ghost }} w-full" :disabled="!selected.length">Déplacer vers ce thème</button>
                </form>
            @endunless
            <form method="POST" action="{{ route('admin.bank.archive') }}">@csrf
                {!! $hidden() !!}<input type="hidden" name="scope" value="selected">@if ($archive)<input type="hidden" name="restore" value="1">@endif
                <template x-for="id in selected" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                <button class="{{ $ghost }} w-full" :disabled="!selected.length">{{ $archive ? 'Restaurer la sélection' : 'Archiver la sélection' }}</button>
            </form>
            <form method="POST" action="{{ route('admin.bank.preview') }}">@csrf
                {!! $hidden() !!}<input type="hidden" name="scope" value="selected"><input type="hidden" name="action" value="delete_questions">
                <template x-for="id in selected" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                <button class="btn min-h-[42px] w-full border-[1.5px] border-bad bg-white text-sm text-bad-ink" :disabled="!selected.length">Supprimer la sélection…</button>
            </form>
            <button type="button" @click="selected = []" :disabled="!selected.length" class="{{ $ghost }} w-full">Désélectionner</button>
                </div>
            </details>
        </div>

        <div class="flex flex-wrap items-center gap-3 text-sm text-muted">
            @if ($archive)
                <span>{{ $matching }} question(s) archivée(s) : hors banque et hors tirage, historique des candidats conservé.</span>
            @else
                <span>{{ $matching }} question(s) affichée(s) · {{ $totalActive }} active(s) sur {{ $total }}</span>
                @if ($totalActive < \App\Enums\TestType::maxQuestions())
                    <span role="alert" class="font-bold text-bad-ink">Attention : moins de {{ \App\Enums\TestType::maxQuestions() }} questions actives, le tirage ne pourra pas proposer {{ \App\Enums\TestType::maxQuestions() }} questions.</span>
                @endif
            @endif
        </div>

        <div class="flex flex-col gap-2.5">
            @forelse ($questions as $q)
                @php $asked = in_array($q->id, $askedIds, true); @endphp
                <article class="flex flex-col gap-2.5 rounded-[14px] p-4 {{ $q->is_active ? '' : 'opacity-60' }}"
                         :class="selected.includes({{ $q->id }}) ? 'border-2 border-brand bg-[#eef3fb]' : 'border border-line bg-white'">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-2">
                            <input type="checkbox" value="{{ $q->id }}" x-model.number="selected" aria-label="Sélectionner {{ $q->code }}" class="size-[22px] cursor-pointer accent-brand">
                            <strong class="text-sm text-navy">{{ $q->code }}</strong>
                            <span class="chip">{{ $typeLabels[$q->type] }}</span>
                            <span class="text-[13px] text-muted">{{ $q->theme->name }}</span>
                            @if ($asked)<span class="chip" title="Déjà posée à des candidats : ne peut pas être supprimée">déjà posée</span>@endif
                            @if (! $q->is_active && ! $archive)<span class="rounded-md bg-bad-soft px-2 py-0.5 text-xs font-bold text-bad-ink">Désactivée</span>@endif
                        </div>
                        <div class="flex flex-wrap items-center gap-1.5">
                            <button type="button" @click="openQuick({{ $q->id }})" class="btn min-h-[38px] rounded-lg border-[1.5px] border-brand bg-brand px-3 text-[13px] text-white" aria-label="Modifier {{ $q->code }}">Modifier</button>
                            @if ($archive)
                                <form method="POST" action="{{ route('admin.bank.archive') }}">@csrf<input type="hidden" name="ids[]" value="{{ $q->id }}"><input type="hidden" name="restore" value="1"><input type="hidden" name="vue" value="archive">
                                    <button class="btn min-h-[38px] rounded-lg border-[1.5px] border-brand bg-white px-3 text-[13px] text-brand">Restaurer</button></form>
                            @else
                                <form method="POST" action="{{ route('admin.bank.toggle', $q) }}">@csrf
                                    <button class="btn min-h-[38px] rounded-lg border-[1.5px] border-brand bg-white px-3 text-[13px] text-brand">{{ $q->is_active ? 'Désactiver' : 'Réactiver' }}</button>
                                </form>
                            @endif
                            <details class="relative">
                                <summary class="btn min-h-[38px] cursor-pointer list-none rounded-lg border-[1.5px] border-[#c5cfdf] bg-white px-3 text-[13px] text-brand" aria-label="Autres actions pour {{ $q->code }}">⋯</summary>
                                <div class="absolute right-0 z-10 mt-1 flex w-52 flex-col gap-1 rounded-[12px] border border-line bg-white p-2 shadow-[0_8px_20px_rgba(15,27,51,0.12)]">
                                    @unless ($archive)
                                        <form method="POST" action="{{ route('admin.bank.duplicate', $q) }}">@csrf<button class="btn w-full min-h-[40px] justify-start border-0 bg-transparent text-sm text-brand">Dupliquer</button></form>
                                        <form method="POST" action="{{ route('admin.bank.archive') }}">@csrf<input type="hidden" name="ids[]" value="{{ $q->id }}">{!! $hidden() !!}
                                            <button class="btn w-full min-h-[40px] justify-start border-0 bg-transparent text-sm text-brand">Archiver</button></form>
                                    @endunless
                                    @if (! $asked)
                                        <form method="POST" action="{{ route('admin.bank.preview') }}">@csrf<input type="hidden" name="action" value="delete_questions"><input type="hidden" name="ids[]" value="{{ $q->id }}">{!! $hidden() !!}
                                            <button class="btn w-full min-h-[40px] justify-start border-0 bg-transparent text-sm text-bad-ink">Supprimer…</button></form>
                                    @else
                                        <p class="px-2 py-1 text-[12px] leading-snug text-muted">Déjà posée : suppression impossible{{ $archive ? '' : ', utilisez Archiver' }}.</p>
                                    @endif
                                </div>
                            </details>
                        </div>
                    </div>
                    <div class="text-base font-semibold leading-snug">{{ $q->text }}</div>
                    <ul class="flex list-none flex-col gap-1">
                        @foreach ($q->options as $o)
                            <li class="text-sm leading-snug {{ $o->is_correct ? 'font-bold text-ok-ink' : 'text-[#334155]' }}">{{ $o->is_correct ? '✓' : '·' }} {{ $o->label }}</li>
                        @endforeach
                    </ul>
                    <div class="text-[13px] leading-snug text-muted">{{ $q->explanation }} <em>Source : {{ $q->source }}</em></div>
                </article>
            @empty
                <p class="panel text-sm text-muted">{{ $archive ? 'Aucune question archivée.' : 'Aucune question ne correspond.' }}</p>
            @endforelse
        </div>
        {{ $questions->links() }}
    @endif

    {{-- Modale d'aperçu d'impact (suppression, fusion) --}}
    <div x-show="impact.open" x-cloak data-impact-modal class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-[rgba(15,27,51,0.55)] p-4 sm:items-center" @click.self="closeImpact()">
        <div role="dialog" aria-modal="true" aria-labelledby="impact-title" class="my-auto w-full max-w-[560px] rounded-[16px] bg-white p-5 shadow-2xl">
            <div x-html="impact.html"></div>
        </div>
    </div>

    {{-- Volet de modification rapide --}}
    <div x-show="quick.open" x-cloak class="fixed inset-0 z-40 flex justify-end bg-[rgba(15,27,51,0.45)]" @click.self="closeQuick()">
        <aside role="dialog" aria-modal="true" aria-label="Modifier la question" class="flex h-full w-full max-w-[640px] flex-col overflow-y-auto bg-white p-5 shadow-2xl">
            <div class="mb-3 flex items-center justify-between gap-2">
                <h2 class="text-lg font-extrabold text-navy">Modifier la question</h2>
                <button type="button" @click="closeQuick()" class="btn min-h-11 border-[1.5px] border-[#c5cfdf] bg-white px-4 text-sm text-brand" aria-label="Fermer">Fermer ✕</button>
            </div>
            <p x-show="quick.loading" class="text-sm text-muted">Chargement…</p>
            <div x-html="quick.html"></div>
        </aside>
    </div>
</div>
@endsection
