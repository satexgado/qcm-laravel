@extends('layouts.admin')

@section('content')
@php
    $old = old('items');
    $items = is_array($old) ? array_values(array_map(fn ($i) => ['id' => $i['id'] ?? null, 'type' => $i['type'] ?? 'choix_unique', 'text' => $i['text'] ?? '', 'help' => $i['help'] ?? '',
        'required' => ! empty($i['required']), 'max_choices' => $i['max_choices'] ?? '', 'low_label' => $i['low_label'] ?? '', 'high_label' => $i['high_label'] ?? '',
        'options' => array_values($i['options'] ?? []), 'existing' => ! empty($i['id'])], $old)) : $initial;
    $typeLabels = ['choix_unique' => 'Choix unique', 'choix_multiple' => 'Choix multiple', 'echelle' => 'Échelle de 1 à 5', 'texte' => 'Réponse libre', 'nuage' => 'Nuage de mots'];
@endphp
<div class="mx-auto flex w-full max-w-[980px] flex-col gap-4" x-data="surveyEditor(@js(['items' => $items, 'locked' => $locked, 'mode' => old('mode', $survey->mode)]))">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xl font-extrabold text-navy">{{ $survey->exists ? 'Modifier le sondage' : 'Nouveau sondage' }}</h2>
        <a href="{{ route('admin.surveys') }}" class="btn-outline btn-sm">← Retour à la liste</a>
    </div>

    @if (session('status'))<div role="status" class="rounded-[10px] bg-brand-soft px-4 py-3 text-sm font-semibold text-navy">{{ session('status') }}</div>@endif
    @if ($errors->any())
        <div role="alert" class="rounded-[10px] bg-bad-soft px-4 py-3 text-sm font-bold text-bad-ink"><ul class="list-disc pl-5">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif
    @if ($locked)
        <div role="note" class="rounded-[10px] border-2 border-warn bg-warn-soft px-4 py-3 text-sm font-semibold text-warn-ink">Ce sondage a déjà reçu des réponses : vous pouvez corriger le texte des questions, les réordonner et en <b>ajouter</b>. Le type et les choix des questions existantes sont figés pour ne pas fausser les résultats.</div>
    @endif
    @if ($survey->exists)
        <div class="panel flex flex-wrap items-center gap-3 !p-4 text-sm">
            <span>Code à saisir sur <b>/s</b> : <b class="font-mono text-lg tracking-widest">{{ $survey->join_code }}</b></span>
            @if ($joinUrl)<span class="text-muted">Lien direct : <span class="font-mono">{{ $joinUrl }}</span></span>@else<span class="text-muted">Aucune adresse réseau détectée (voir la page Salle).</span>@endif
        </div>
    @endif

    <form method="POST" action="{{ $survey->exists ? route('admin.surveys.update', $survey) : route('admin.surveys.store') }}" class="flex flex-col gap-4">
        @csrf
        @if ($survey->exists) @method('PUT') @endif

        <div class="panel flex flex-col gap-4 !p-5">
            <div class="flex flex-col gap-1.5"><label for="f-title" class="label">Titre</label><input id="f-title" name="title" value="{{ old('title', $survey->title) }}" maxlength="160" required class="input"></div>
            <div class="flex flex-col gap-1.5"><label for="f-desc" class="label">Consigne (facultatif)</label><textarea id="f-desc" name="description" rows="2" maxlength="2000" class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white px-3 py-2 text-base">{{ old('description', $survey->description) }}</textarea></div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="flex flex-col gap-1.5">
                    <label for="f-mode" class="label">Type</label>
                    @if ($started)
                        <div class="input-sm flex items-center bg-[#f3f6fb]">{{ $survey->modeLabel() }} <span class="ml-2 text-[13px] text-muted">(figé : le sondage a été ouvert)</span></div>
                    @else
                        <select id="f-mode" name="mode" x-model="mode" class="input-sm">
                            <option value="questionnaire">Questionnaire rapide : chacun répond à son rythme</option>
                            <option value="direct">Session en direct : l'animateur ouvre les questions une par une</option>
                        </select>
                    @endif
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="f-anon" class="label">Identité des participants</label>
                    @if ($started)
                        <div class="input-sm flex items-center bg-[#f3f6fb]">{{ ['anonyme' => 'Anonyme', 'prenom' => 'Prénom facultatif', 'nom' => 'Prénom et nom obligatoires'][$survey->anonymity] }}</div>
                    @else
                        <select id="f-anon" name="anonymity" class="input-sm">
                            @foreach (['anonyme' => 'Anonyme (rien n\'est demandé)', 'prenom' => 'Prénom facultatif', 'nom' => 'Prénom et nom obligatoires'] as $v => $l)
                                <option value="{{ $v }}" @selected(old('anonymity', $survey->anonymity) === $v)>{{ $l }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <div class="flex flex-col gap-1.5" x-show="mode === 'questionnaire'">
                    <label for="f-res" class="label">Résultats visibles des participants</label>
                    <select id="f-res" name="results_policy" class="input-sm">
                        @foreach (['animateur' => 'À la fermeture du sondage', 'apres_reponse' => 'Dès qu\'ils ont terminé', 'jamais' => 'Jamais'] as $v => $l)
                            <option value="{{ $v }}" @selected(old('results_policy', $survey->results_policy) === $v)>{{ $l }}</option>
                        @endforeach
                    </select>
                    <p class="text-[13px] text-muted">Seuls les totaux sont montrés, jamais un texte libre.</p>
                </div>
                <input type="hidden" name="results_policy" value="animateur" x-bind:disabled="mode === 'questionnaire'">
            </div>

            @if (config('qcm.survey_max_per_ip') > 0)
                <label class="flex items-start gap-2 text-[15px] font-bold"><input type="hidden" name="device_limit" value="0"><input type="checkbox" name="device_limit" value="1" @checked(old('device_limit', $survey->device_limit ?? true)) class="mt-0.5 h-5 w-5 flex-none">
                    <span>Limiter les participations répétées<span class="block text-[13px] font-normal text-muted">{{ config('qcm.survey_max_per_ip') }} au maximum depuis un même appareil du réseau (freine le vote en navigation privée). Décochez si les participants passent par un même relais internet.</span></span>
                </label>
            @endif

            <div class="flex flex-col gap-3 rounded-[10px] bg-[#f3f6fb] p-4" x-show="mode === 'direct'" x-cloak>
                <label class="flex items-center gap-2 text-[15px] font-bold"><input type="hidden" name="qa_enabled" value="0"><input type="checkbox" name="qa_enabled" value="1" @checked(old('qa_enabled', $survey->qa_enabled)) class="h-5 w-5"> Autoriser les questions du public (Q&amp;R)</label>
                <div class="flex flex-col gap-1.5">
                    <label for="f-mod" class="label">Modération des questions du public</label>
                    <select id="f-mod" name="qa_moderation" class="input-sm">
                        <option value="directe" @selected(old('qa_moderation', $survey->qa_moderation) === 'directe')>Publication directe (vous pouvez masquer ensuite)</option>
                        <option value="pre" @selected(old('qa_moderation', $survey->qa_moderation) === 'pre')>Validation par l'animateur avant publication</option>
                    </select>
                </div>
            </div>
            <input type="hidden" name="qa_moderation" value="directe" x-bind:disabled="mode === 'direct'">
        </div>

        <div class="flex flex-col gap-3">
            <h3 class="text-lg font-extrabold text-navy">Questions (<span x-text="items.length"></span>)</h3>
            <template x-for="(it, i) in items" :key="it.key">
                <div class="panel flex flex-col gap-3 !p-4">
                    <input type="hidden" :name="`items[${i}][id]`" :value="it.id ?? ''">
                    <input type="hidden" :name="`items[${i}][type]`" :value="it.type">
                    <input type="hidden" :name="`items[${i}][required]`" :value="it.required ? 1 : 0">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="chip" x-text="'Question ' + (i + 1)"></span>
                        <select class="input-sm !w-auto" x-model="it.type" :disabled="locked && it.existing" aria-label="Type de question" @change="typeChanged(it)">
                            @foreach ($typeLabels as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
                        </select>
                        <label class="flex items-center gap-1.5 text-sm font-semibold"><input type="checkbox" x-model="it.required" :disabled="locked && it.existing" class="h-4 w-4"> Obligatoire</label>
                        <span class="ml-auto flex gap-1">
                            <button type="button" class="btn btn-sm border-[1.5px] border-line bg-white" @click="move(i, -1)" :disabled="i === 0" aria-label="Monter">↑</button>
                            <button type="button" class="btn btn-sm border-[1.5px] border-line bg-white" @click="move(i, 1)" :disabled="i === items.length - 1" aria-label="Descendre">↓</button>
                            <button type="button" class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" @click="remove(i)" :disabled="locked && it.existing" aria-label="Supprimer la question">✕</button>
                        </span>
                    </div>
                    <input class="input-sm" :name="`items[${i}][text]`" x-model="it.text" maxlength="500" placeholder="Énoncé de la question" aria-label="Énoncé" required>
                    <input class="input-sm" :name="`items[${i}][help]`" x-model="it.help" maxlength="255" placeholder="Précision (facultatif)" aria-label="Précision">

                    <div x-show="it.type === 'choix_unique' || it.type === 'choix_multiple'" class="flex flex-col gap-2">
                        <template x-for="(o, j) in it.options" :key="j">
                            <div class="flex items-center gap-2">
                                <input class="input-sm" :name="`items[${i}][options][]`" x-model="it.options[j]" maxlength="200" :readonly="locked && it.existing" :placeholder="'Choix ' + (j + 1)" :aria-label="'Choix ' + (j + 1)">
                                <button type="button" class="btn btn-sm border-[1.5px] border-line bg-white" @click="it.options.splice(j, 1)" x-show="!(locked && it.existing) && it.options.length > 2" aria-label="Retirer ce choix">✕</button>
                            </div>
                        </template>
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" class="btn-outline btn-sm" @click="it.options.push('')" x-show="!(locked && it.existing) && it.options.length < 12">+ Ajouter un choix</button>
                            <label class="flex items-center gap-2 text-sm font-semibold" x-show="it.type === 'choix_multiple'">Choix maximum
                                <input type="number" min="1" max="12" class="input-sm !w-20" :name="`items[${i}][max_choices]`" x-model="it.max_choices" :readonly="locked && it.existing" placeholder="∞"></label>
                        </div>
                    </div>
                    <div x-show="it.type === 'echelle'" class="grid gap-2 sm:grid-cols-2">
                        <input class="input-sm" :name="`items[${i}][low_label]`" x-model="it.low_label" maxlength="40" placeholder="Libellé du 1 (ex. Pas du tout)" :readonly="locked && it.existing" aria-label="Libellé du 1">
                        <input class="input-sm" :name="`items[${i}][high_label]`" x-model="it.high_label" maxlength="40" placeholder="Libellé du 5 (ex. Tout à fait)" :readonly="locked && it.existing" aria-label="Libellé du 5">
                    </div>
                    <p class="text-[13px] text-muted" x-show="it.type === 'texte'">Les participants répondent en quelques lignes (280 caractères au plus).</p>
                    <p class="text-[13px] text-muted" x-show="it.type === 'nuage'">Chaque participant saisit jusqu'à 3 mots ; les mots identiques sont regroupés (la casse et les accents sont ignorés).</p>
                </div>
            </template>
            <button type="button" class="btn-outline self-start" @click="add()" x-show="items.length < 60">+ Ajouter une question</button>
        </div>

        <div class="sticky bottom-0 z-10 flex flex-wrap items-center gap-3 border-t border-line bg-page/95 py-3">
            <button class="btn-primary min-h-[48px] px-6">Enregistrer</button>
            <span class="text-sm text-muted">
                @if ($survey->status === \App\Models\Survey::OPEN)
                    Le sondage est ouvert : vos changements apparaissent chez les participants après l'enregistrement.
                @elseif ($survey->status === \App\Models\Survey::CLOSED)
                    Le sondage est fermé : enregistrer ne le rouvre pas.
                @else
                    Le sondage reste en brouillon tant que vous ne l'ouvrez pas depuis la liste{{ $survey->isDirect() ? ' (ou en démarrant la session)' : '' }}.
                @endif
            </span>
        </div>
    </form>
</div>
@endsection
