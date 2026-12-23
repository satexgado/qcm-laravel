@extends('layouts.app')

@section('title', $survey->title)

@section('body')
<main class="mx-auto flex w-full max-w-[640px] flex-1 flex-col gap-4 px-4 py-5" x-data="surveyPage(@js($cfg))" x-cloak>
    <header class="flex flex-col gap-1 rounded-2xl bg-navy px-5 py-4 text-white">
        <div class="text-[12px] font-semibold uppercase tracking-[0.08em] text-[#c9d6ee]">{{ \App\Models\Setting::get('title') }}</div>
        <h1 class="text-[22px] font-extrabold leading-tight">{{ $survey->title }}</h1>
    </header>

    <div role="status" x-show="offline" class="rounded-[10px] bg-warn-soft px-4 py-2.5 text-sm font-bold text-warn-ink">Connexion perdue : vos réponses sont gardées sur cet appareil et partiront dès le retour du réseau.</div>

    <div x-show="loading" class="text-center text-muted">Chargement…</div>
    <div x-show="gone" class="card p-6 text-center font-bold">Ce sondage n'existe plus. <a href="{{ route('survey.enter') }}" class="underline">Saisir un autre code</a></div>

    <template x-if="s && !gone">
        <div class="flex flex-col gap-4">
            <p x-show="s.survey.description" class="whitespace-pre-line text-[15px] leading-snug text-muted" x-text="s.survey.description"></p>

            {{-- Pas encore ouvert / terminé --}}
            <div x-show="s.survey.status === 'brouillon'" class="card p-6 text-center"><div class="text-lg font-extrabold text-navy">Ce sondage n'est pas encore ouvert.</div><p class="mt-1 text-sm text-muted">Cette page se met à jour toute seule : gardez-la ouverte.</p></div>
            <div x-show="s.survey.status === 'ferme'" class="card p-5 text-center"><div class="text-lg font-extrabold text-navy" x-text="isDirect ? 'La session est terminée. Merci !' : 'Ce sondage est fermé. Merci !'"></div></div>

            <div x-show="limited && !s.mine.joined && open" role="alert" class="card p-6 text-center text-base font-bold text-warn-ink" x-text="limited"></div>

            {{-- Nom demandé --}}
            <form x-show="needsName" @submit.prevent="join()" class="card flex flex-col gap-3 p-5">
                <h2 class="text-lg font-extrabold text-navy" x-text="s.survey.anonymity === 'nom' ? 'Qui êtes-vous ?' : 'Votre prénom (facultatif)'"></h2>
                <input class="input" x-model="names.first" maxlength="80" autocomplete="given-name" placeholder="Prénom" aria-label="Prénom" :required="s.survey.anonymity === 'nom'">
                <input class="input" x-model="names.last" maxlength="80" autocomplete="family-name" placeholder="Nom" aria-label="Nom" x-show="s.survey.anonymity === 'nom'" :required="s.survey.anonymity === 'nom'">
                <div role="alert" class="field-err" x-show="nameError" x-text="nameError"></div>
                <button class="btn-primary min-h-[52px] text-base">Participer</button>
            </form>

            {{-- Merci (questionnaire terminé) --}}
            <div x-show="s.mine.joined && !isDirect && completed && open" class="card flex flex-col items-center gap-3 p-6 text-center">
                <div class="text-5xl" aria-hidden="true">✅</div>
                <div class="text-xl font-extrabold text-navy">Merci pour vos réponses !</div>
                <button type="button" class="btn-outline" @click="editing = true">Modifier mes réponses</button>
            </div>

            {{-- Attente (session en direct sans question affichée) --}}
            <div x-show="isDirect && open && s.mine.joined && !items.length" class="card flex flex-col items-center gap-2 p-8 text-center">
                <div class="text-4xl" aria-hidden="true">⏳</div>
                <div class="text-lg font-extrabold text-navy">En attente de la prochaine question…</div>
                <p class="text-sm text-muted">Gardez cette page ouverte : elle se met à jour toute seule.</p>
            </div>

            {{-- Questions --}}
            <template x-for="(it, n) in items" :key="it.id">
                <section class="card flex flex-col gap-3 p-5" x-show="s.mine.joined && (isDirect || !completed || !open)" :id="'q-' + it.id" :class="isMissing(it) ? '!border-bad !border-2' : ''">
                    <div class="flex items-start gap-2">
                        <span class="chip" x-show="!isDirect" x-text="(n + 1) + '/' + items.length"></span>
                        <h2 class="flex-1 text-[18px] font-extrabold leading-snug" x-text="it.text"></h2>
                        <span class="text-[13px] font-bold text-bad" x-show="it.required && !isDirect">obligatoire</span>
                    </div>
                    <p class="text-sm text-muted" x-show="it.help" x-text="it.help"></p>
                    <p class="rounded-lg bg-[#f3f6fb] px-3 py-2 text-sm font-semibold text-muted" x-show="isDirect && it.status === 'fermee'">Cette question est fermée.</p>

                    {{-- Choix --}}
                    <div class="flex flex-col gap-2" x-show="it.type === 'choix_unique' || it.type === 'choix_multiple'" :role="it.type === 'choix_unique' ? 'radiogroup' : 'group'">
                        <p class="text-[13px] font-semibold text-muted" x-show="it.type === 'choix_multiple'" x-text="it.max_choices ? 'Plusieurs réponses possibles (' + it.max_choices + ' au plus)' : 'Plusieurs réponses possibles'"></p>
                        <template x-for="o in it.options" :key="o.id">
                            <button type="button" @click="pick(it, o.id)" :disabled="!canAnswer(it)" :role="it.type === 'choix_unique' ? 'radio' : 'checkbox'" :aria-checked="picked(it, o.id)"
                                    class="flex min-h-[52px] items-center gap-3 rounded-xl border-2 px-4 py-3 text-left text-[16px] font-semibold transition-colors"
                                    :class="picked(it, o.id) ? 'border-brand bg-brand-soft text-navy' : 'border-line bg-white'">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center border-2 border-brand text-sm font-extrabold text-white" :class="[it.type === 'choix_unique' ? 'rounded-full' : 'rounded-md', picked(it, o.id) ? 'bg-brand' : 'bg-white']" x-text="picked(it, o.id) ? '✓' : ''"></span>
                                <span x-text="o.label"></span>
                            </button>
                        </template>
                    </div>

                    {{-- Échelle --}}
                    <div class="flex flex-col gap-2" x-show="it.type === 'echelle'">
                        <div class="grid grid-cols-5 gap-2">
                            <template x-for="v in [1, 2, 3, 4, 5]" :key="v">
                                <button type="button" @click="scale(it, v)" :disabled="!canAnswer(it)" :aria-pressed="ans(it).number === v" :aria-label="'Note ' + v"
                                        class="min-h-[56px] rounded-xl border-2 text-xl font-extrabold transition-colors" :class="ans(it).number === v ? 'border-brand bg-brand text-white' : 'border-line bg-white text-navy'" x-text="v"></button>
                            </template>
                        </div>
                        <div class="flex justify-between text-[13px] text-muted"><span x-text="it.low_label || ''"></span><span x-text="it.high_label || ''"></span></div>
                    </div>

                    {{-- Réponse libre --}}
                    <div class="flex flex-col gap-1" x-show="it.type === 'texte'">
                        <textarea rows="3" maxlength="280" class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white px-3 py-2 text-[17px]" :disabled="!canAnswer(it)" placeholder="Votre réponse" :aria-label="it.text"
                                  :value="ans(it).text" @input="edit(it, { text: $event.target.value })"></textarea>
                        <div class="text-right text-[12px] text-muted" x-text="(ans(it).text || '').length + ' / 280'"></div>
                    </div>

                    {{-- Nuage de mots --}}
                    <div class="flex flex-col gap-2" x-show="it.type === 'nuage'">
                        <input class="input" maxlength="140" :disabled="!canAnswer(it)" placeholder="Jusqu'à 3 mots, séparés par une virgule" :aria-label="it.text" :value="ans(it).wordsText" @input="edit(it, { wordsText: $event.target.value })">
                        <div class="flex flex-wrap gap-1.5"><template x-for="w in words(it)" :key="w"><span class="chip" x-text="w"></span></template></div>
                    </div>

                    <div role="alert" class="field-err" x-show="errors[it.id]" x-text="errors[it.id]"></div>
                    <div role="alert" class="field-err" x-show="isMissing(it)">Cette question est obligatoire.</div>

                    {{-- Résultats (totaux seulement) --}}
                    <template x-if="showResult(it)"><div class="flex flex-col gap-2 rounded-xl bg-[#f3f6fb] p-3">
                        <div class="text-[13px] font-extrabold uppercase tracking-wide text-navy">Résultats <span class="font-semibold normal-case text-muted" x-text="'(' + resultFor(it).n + ' réponse' + (resultFor(it).n > 1 ? 's' : '') + ')'"></span></div>
                        <template x-if="resultFor(it) && resultFor(it).options">
                            <div class="flex flex-col gap-2"><template x-for="o in resultFor(it).options" :key="o.id"><div class="flex flex-col gap-1"><div class="flex justify-between gap-2 text-[14px]"><span x-text="o.label"></span><b x-text="o.pct + ' %'"></b></div><div class="h-2.5 rounded-full bg-white"><div class="h-2.5 rounded-full bg-brand transition-all" :style="`width:${o.pct}%`"></div></div></div></template></div>
                        </template>
                        <template x-if="resultFor(it) && resultFor(it).dist">
                            <div class="flex flex-col gap-1.5"><template x-for="(c, k) in resultFor(it).dist" :key="k"><div class="flex items-center gap-2 text-[14px]"><b class="w-4" x-text="k + 1"></b><div class="h-2.5 flex-1 rounded-full bg-white"><div class="h-2.5 rounded-full bg-brand transition-all" :style="`width:${resultFor(it).n ? c / resultFor(it).n * 100 : 0}%`"></div></div><span class="w-8 text-right" x-text="c"></span></div></template><div class="text-[14px] font-bold" x-show="resultFor(it).avg !== null" x-text="'Moyenne : ' + String(resultFor(it).avg).replace('.', ',')"></div></div>
                        </template>
                        <template x-if="resultFor(it) && resultFor(it).words">
                            <div class="flex flex-wrap items-baseline justify-center gap-x-3 gap-y-1"><template x-for="w in resultFor(it).words" :key="w.word"><span class="font-extrabold text-navy" :style="`font-size:${cloud(w, resultFor(it).words)}px`" x-text="w.word"></span></template></div>
                        </template>
                    </div></template>
                </section>
            </template>

            {{-- Envoi du questionnaire --}}
            <div class="flex flex-col gap-2" x-show="!isDirect && open && s.mine.joined && !completed && items.length">
                <button type="button" class="btn-primary min-h-[56px] text-lg" @click="complete()" :disabled="busyComplete">Envoyer mes réponses</button>
                <div role="alert" class="field-err text-center" x-show="errors[0]" x-text="errors[0]"></div>
                <p class="text-center text-[13px] text-muted">Vos réponses sont enregistrées au fur et à mesure.</p>
            </div>

            {{-- Q&R --}}
            <section class="card flex flex-col gap-3 p-5" x-show="isDirect && s.survey.qa_enabled && s.mine.joined" aria-labelledby="qa-title">
                <h2 id="qa-title" class="text-lg font-extrabold text-navy">Poser une question</h2>
                <template x-if="open && !s.survey.qa_locked">
                    <form class="flex flex-col gap-2" @submit.prevent="ask()">
                        <textarea rows="2" maxlength="500" x-model="qaText" class="w-full rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white px-3 py-2 text-[17px]" placeholder="Votre question à l'animateur" aria-label="Votre question"></textarea>
                        <button class="btn-primary min-h-[48px]" :disabled="qaBusy || qaText.trim().length < 3">Envoyer ma question</button>
                        <p class="text-sm font-semibold text-navy" x-show="qaMsg" role="status" x-text="qaMsg"></p>
                    </form>
                </template>
                <p class="rounded-lg bg-[#f3f6fb] px-3 py-2 text-sm font-semibold text-muted" x-show="s.survey.qa_locked">Les questions sont fermées.</p>
                <div class="flex flex-col gap-2" x-show="s.qa.length">
                    <h3 class="text-[13px] font-extrabold uppercase tracking-wide text-muted">Questions du public</h3>
                    <template x-for="q in s.qa" :key="q.id">
                        <div class="flex items-start gap-3 rounded-xl border border-line p-3" :class="q.answered ? 'opacity-60' : ''">
                            <button type="button" @click="vote(q)" :disabled="s.survey.qa_locked || q.answered" :aria-pressed="isVoted(q)" :aria-label="'Voter pour cette question, ' + q.votes + ' vote(s)'"
                                    class="flex min-h-[48px] min-w-[52px] flex-col items-center justify-center rounded-lg border-2 px-2 text-sm font-extrabold" :class="isVoted(q) ? 'border-brand bg-brand text-white' : 'border-line bg-white text-navy'">
                                <span aria-hidden="true">▲</span><span x-text="q.votes"></span></button>
                            <div class="flex-1"><div class="text-[15px]" x-text="q.text"></div><div class="text-[12px] text-muted"><span x-text="q.author || 'Anonyme'"></span><span x-show="q.answered"> · répondue</span></div></div>
                        </div>
                    </template>
                </div>
            </section>
        </div>
    </template>
</main>
@endsection
