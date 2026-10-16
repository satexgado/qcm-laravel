@extends('layouts.admin')

@section('content')
@php
    $typeLabels = \App\Models\Question::TYPE_LABELS;
    $hidden = fn () => collect($filters)->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v, $k) => '<input type="hidden" name="'.e($k).'" value="'.e($v).'">')->implode('');
    $countColor = fn ($act, $tot) => $act === 0 ? 'text-bad-ink' : ($act === $tot ? 'text-ok-ink' : 'text-[#8a4b00]');
@endphp

<div x-data="adminPage({ visibleIds: @js($questions->pluck('id')->all()) })" class="flex flex-col gap-4">
    @if (Route::has('admin.bank.create'))
        <div class="panel flex flex-wrap items-center gap-2.5">
            <a href="{{ route('admin.bank.create') }}" class="btn-primary min-h-[46px] no-underline">+ Nouvelle question</a>
            <a href="{{ route('admin.bank.import') }}" class="btn min-h-[46px] border-[1.5px] border-brand bg-white text-brand no-underline">Importer (Excel)</a>
            <a href="{{ route('admin.bank.export') }}" class="btn min-h-[46px] border-[1.5px] border-brand bg-white text-brand no-underline">Exporter la banque (Excel)</a>
            @if (collect($filters)->filter(fn ($v) => $v !== null && $v !== '')->isNotEmpty())
                <a href="{{ route('admin.bank.export', $filters + ['scope' => 'filtered']) }}" class="btn min-h-[46px] border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand no-underline">Exporter les {{ $matching }} affichées</a>
            @endif
        </div>
    @endif
    <form method="GET" action="{{ route('admin.bank') }}" class="panel flex flex-wrap items-end gap-3">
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
        <div class="flex flex-[1_1_160px] flex-col gap-1.5">
            <label for="b-state" class="text-[13px] font-bold text-[#334155]">État</label>
            <select id="b-state" name="state" class="input-sm">
                <option value="">Toutes</option>
                <option value="on" @selected(($filters['state'] ?? '') === 'on')>Actives</option>
                <option value="off" @selected(($filters['state'] ?? '') === 'off')>Désactivées</option>
            </select>
        </div>
        <button class="btn-primary min-h-[46px]">Filtrer</button>
        <a href="{{ route('admin.bank') }}" class="btn min-h-[46px] border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand">Réinitialiser</a>
    </form>

    <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,420px),1fr))] items-start gap-4">
        <div class="panel flex flex-col gap-1">
            <h2 class="mb-2 text-base font-extrabold text-navy">Par thème</h2>
            @foreach ($themes as $t)
                <div class="flex flex-wrap items-center gap-2 border-t border-[#eef1f6] py-2">
                    <span class="min-w-0 flex-[1_1_180px] text-sm leading-snug">{{ $t->name }}</span>
                    <span class="flex-none text-[13px] font-bold tabular-nums {{ $countColor($t->active_count, $t->questions_count) }}">{{ $t->active_count }} / {{ $t->questions_count }}</span>
                    <div class="flex flex-none gap-1.5">
                        @foreach ([1 => ['Activer', 'border-ok text-ok-ink'], 0 => ['Désactiver', 'border-bad text-bad-ink']] as $on => [$lab, $cls])
                            <form method="POST" action="{{ route('admin.bank.bulk') }}">@csrf
                                <input type="hidden" name="scope" value="theme"><input type="hidden" name="scope_theme" value="{{ $t->id }}"><input type="hidden" name="on" value="{{ $on }}">
                                <button class="btn btn-sm border-[1.5px] bg-white {{ $cls }}" aria-label="{{ $lab }} {{ $t->name }}"
                                        @disabled($on ? $t->active_count === $t->questions_count : $t->active_count === 0)>{{ $lab }}</button>
                            </form>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        <div class="flex flex-col gap-4">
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
                </div>
                <p class="text-[13px] leading-snug text-muted">« Affichées » = les {{ $matching }} questions correspondant aux filtres ci-dessus (toutes pages).</p>
            </div>
        </div>
    </div>

    {{-- Barre de sélection (page courante) --}}
    <div class="sticky top-0 z-[5] flex flex-wrap items-center gap-2.5 rounded-[14px] border border-line bg-white px-4 py-2.5 shadow-[0_6px_16px_rgba(15,27,51,0.06)]">
        <label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm font-bold">
            <input type="checkbox" :checked="allSelected" @change="toggleAll()" class="size-[22px] cursor-pointer accent-brand">
            Tout sélectionner (page)
        </label>
        <span class="text-sm text-muted" x-text="selected.length ? selected.length + ' question(s) sélectionnée(s)' : 'Aucune sélection'"></span>
        <span class="flex-1"></span>
        @foreach ([1 => ['Activer la sélection', 'btn-ok'], 0 => ['Désactiver la sélection', 'btn-bad']] as $on => [$lab, $cls])
            <form method="POST" action="{{ route('admin.bank.bulk') }}">@csrf
                <input type="hidden" name="scope" value="selected"><input type="hidden" name="on" value="{{ $on }}">
                <template x-for="id in selected" :key="id"><input type="hidden" name="ids[]" :value="id"></template>
                <button class="{{ $cls }} min-h-[42px] text-sm" :disabled="!selected.length">{{ $lab }}</button>
            </form>
        @endforeach
        <button type="button" @click="selected = []" :disabled="!selected.length" class="btn min-h-[42px] border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand">Désélectionner</button>
    </div>

    <div class="flex flex-wrap items-center gap-3 text-sm text-muted">
        <span>{{ $matching }} question(s) affichée(s) · {{ $totalActive }} active(s) sur {{ $total }}</span>
        @if ($totalActive < \App\Enums\TestType::maxQuestions())
            <span role="alert" class="font-bold text-bad-ink">Attention : moins de {{ \App\Enums\TestType::maxQuestions() }} questions actives, le tirage ne pourra pas proposer {{ \App\Enums\TestType::maxQuestions() }} questions.</span>
        @endif
    </div>

    <div class="flex flex-col gap-2.5">
        @foreach ($questions as $q)
            <article class="flex flex-col gap-2.5 rounded-[14px] p-4 {{ $q->is_active ? '' : 'opacity-60' }}"
                     :class="selected.includes({{ $q->id }}) ? 'border-2 border-brand bg-[#eef3fb]' : 'border border-line bg-white'">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <input type="checkbox" value="{{ $q->id }}" x-model.number="selected" aria-label="Sélectionner {{ $q->code }}" class="size-[22px] cursor-pointer accent-brand">
                        <strong class="text-sm text-navy">{{ $q->code }}</strong>
                        <span class="chip">{{ $typeLabels[$q->type] }}</span>
                        <span class="text-[13px] text-muted">{{ $q->theme->name }}</span>
                        @unless ($q->is_active)<span class="rounded-md bg-bad-soft px-2 py-0.5 text-xs font-bold text-bad-ink">Désactivée</span>@endunless
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        @if (Route::has('admin.bank.edit'))<a href="{{ route('admin.bank.edit', $q) }}" class="btn min-h-[38px] rounded-lg border-[1.5px] border-brand bg-brand px-3 text-[13px] text-white no-underline">Modifier</a>@endif
                        <form method="POST" action="{{ route('admin.bank.toggle', $q) }}">@csrf
                            <button class="btn min-h-[38px] rounded-lg border-[1.5px] border-brand bg-white px-3 text-[13px] text-brand">{{ $q->is_active ? 'Désactiver' : 'Réactiver' }}</button>
                        </form>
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
        @endforeach
    </div>
    {{ $questions->links() }}
</div>
@endsection
