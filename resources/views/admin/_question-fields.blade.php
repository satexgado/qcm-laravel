{{-- Champs d'une question (formulaire d'édition et lignes de l'aperçu d'import). Variables : $d (question normalisée), $themes, $asked, $open, [$withCode], [$uid] --}}
@php
    $uid = $uid ?? 'q';
    $asked = $asked ?? 0;
    $open = $open ?? 0;
    $archived = $archived ?? false;
    $init = ['type' => $d['type'] ?: 'u', 'options' => $d['options'], 'asked' => $asked, 'open' => $open];
    $lbl = 'text-[13px] font-bold text-[#334155]';
@endphp
<div x-data="questionFields(@js($init))" class="flex flex-col gap-4">
    @if ($asked > 0)
        <div role="status" class="rounded-[10px] border border-warn bg-warn-soft px-3.5 py-3 text-sm leading-snug text-warn-ink">
            Cette question a déjà été posée <strong>{{ $asked }} fois</strong> : les notes déjà calculées ne changent pas. Vous pouvez corriger les textes et ajouter une proposition, mais plus changer son type ni retirer une proposition.
        </div>
    @endif
    @if ($open > 0)
        <div role="alert" class="rounded-[10px] border border-bad bg-bad-soft px-3.5 py-3 text-sm leading-snug text-bad-ink">
            <strong>{{ $open }} test(s) en cours</strong> contiennent cette question : les bonnes réponses et le nombre de propositions ne peuvent pas être modifiés avant la fin de ces tests.
        </div>
    @endif

    @if ($withCode ?? false)
        <div class="flex flex-col gap-1.5 sm:w-48">
            <label for="{{ $uid }}-code" class="{{ $lbl }}">Code <span class="font-normal text-muted">(vide = nouvelle question)</span></label>
            <input id="{{ $uid }}-code" name="code" value="{{ $d['code'] }}" maxlength="10" class="input-sm font-mono">
        </div>
    @endif

    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <div class="flex flex-col gap-1.5">
            <label for="{{ $uid }}-theme" class="{{ $lbl }}">Thème</label>
            <select id="{{ $uid }}-theme" name="theme" class="input-sm">
                @if ($d['theme'] !== '' && ! in_array($d['theme'], $themes, true))<option value="{{ $d['theme'] }}" selected>{{ $d['theme'] }} (nouveau)</option>@endif
                @foreach ($themes as $t)<option value="{{ $t }}" @selected(mb_strtolower($t) === mb_strtolower($d['theme']))>{{ $t }}</option>@endforeach
            </select>
            <input name="new_theme" placeholder="… ou créer un nouveau thème" maxlength="120" class="input-sm" aria-label="Nouveau thème">
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="{{ $uid }}-type" class="{{ $lbl }}">Type de question</label>
            <input type="hidden" name="type" :value="type">
            <select id="{{ $uid }}-type" class="input-sm" :disabled="asked > 0" x-model="type" @change="setType($event.target.value)">
                @foreach (\App\Models\Question::TYPE_LABELS as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
            </select>
        </div>
    </div>

    <div class="flex flex-col gap-1.5">
        <label for="{{ $uid }}-text" class="{{ $lbl }}">Question</label>
        <textarea id="{{ $uid }}-text" name="text" rows="3" maxlength="1000" required class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white p-3 text-base">{{ $d['text'] }}</textarea>
    </div>

    <fieldset class="flex flex-col gap-2 rounded-[12px] border border-line p-3">
        <legend class="px-1 text-[13px] font-bold text-[#334155]" x-text="isVF ? 'Bonne réponse' : (type === 'm' ? 'Propositions (cochez toutes les bonnes réponses : au moins 2)' : 'Propositions (choisissez la bonne réponse)')"></legend>

        <template x-for="(o, i) in opts" :key="i">
            <span class="contents">
                <input type="hidden" name="options[]" :value="o.label">
                <input type="hidden" name="correct[]" :value="i" :disabled="!o.correct">
            </span>
        </template>

        <template x-for="(o, i) in opts" :key="'row' + i">
            <div class="flex flex-wrap items-center gap-2">
                <span class="w-6 flex-none text-center text-sm font-extrabold text-navy" x-text="letter(i)"></span>
                <input :type="type === 'm' ? 'checkbox' : 'radio'" :checked="o.correct" :disabled="locked" @click="pick(i)" :name="'pick-{{ $uid }}'" :aria-label="'Proposition ' + letter(i) + ' correcte'" class="size-[22px] flex-none cursor-pointer accent-brand">
                <template x-if="isVF"><span class="min-w-0 flex-1 text-base font-semibold" x-text="o.label"></span></template>
                <template x-if="!isVF"><input type="text" x-model="o.label" maxlength="500" :aria-label="'Texte de la proposition ' + letter(i)" class="input-sm min-w-0 flex-[1_1_200px]"></template>
                <span class="flex flex-none gap-1" x-show="!isVF">
                    <button type="button" x-show="canMove" @click="move(i, -1)" :disabled="i === 0" aria-label="Monter" class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-brand">↑</button>
                    <button type="button" x-show="canMove" @click="move(i, 1)" :disabled="i === opts.length - 1" aria-label="Descendre" class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-brand">↓</button>
                    <button type="button" x-show="canRemove" @click="remove(i)" aria-label="Retirer cette proposition" class="btn btn-sm border-[1.5px] border-bad bg-white text-bad">✕</button>
                </span>
            </div>
        </template>

        <div class="flex flex-wrap items-center gap-3" x-show="!isVF">
            <button type="button" @click="add()" :disabled="!canAdd" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand">+ Ajouter une proposition</button>
            <span class="text-[13px] text-muted" x-text="goodCount + ' bonne(s) réponse(s) cochée(s) sur ' + opts.length + ' (maximum 8 propositions)'"></span>
        </div>
    </fieldset>

    <div class="flex flex-col gap-1.5">
        <label for="{{ $uid }}-expl" class="{{ $lbl }}">Explication <span class="font-normal text-muted">(affichée dans le détail du résultat)</span></label>
        <textarea id="{{ $uid }}-expl" name="explanation" rows="2" maxlength="2000" class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white p-3 text-sm">{{ $d['explanation'] }}</textarea>
    </div>
    <div class="grid grid-cols-1 items-end gap-3 sm:grid-cols-[1fr_auto]">
        <div class="flex flex-col gap-1.5">
            <label for="{{ $uid }}-src" class="{{ $lbl }}">Source</label>
            <input id="{{ $uid }}-src" name="source" value="{{ $d['source'] }}" maxlength="500" placeholder="{{ \App\Services\QuestionBank::DEFAULT_SOURCE }}" class="input-sm">
        </div>
        <label class="flex min-h-11 cursor-pointer items-center gap-2.5 text-sm font-bold">
            <input type="checkbox" name="is_active" value="1" @checked(($d['active'] ?? true) && ! $archived) @disabled($archived) class="size-[22px] cursor-pointer accent-brand"> Question active @if ($archived) <span class="font-normal text-muted">(archivée : restaurez-la d'abord)</span>@endif
        </label>
    </div>
</div>
