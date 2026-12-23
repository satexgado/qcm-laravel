@extends('layouts.admin')

@section('content')
<div class="flex flex-col gap-4"
     x-data="surveyPilot(@js(['initial' => $data, 'dataUrl' => route('admin.surveys.live.data', $survey), 'actUrl' => route('admin.surveys.live.act', $survey), 'qaUrl' => route('admin.surveys.qa.moderate', [$survey, '__ID__'])]))">

    <div class="panel flex flex-wrap items-center gap-3 !p-4">
        <div class="flex flex-1 flex-col gap-0.5">
            <h2 class="text-xl font-extrabold text-navy">{{ $survey->title }}</h2>
            <div class="text-sm text-muted">Code <b class="font-mono text-lg tracking-widest text-ink">{{ $survey->join_code }}</b>
                @if ($joinUrl) · <span class="font-mono">{{ $joinUrl }}</span>@endif
                · <b x-text="d.respondents"></b> participant(s) connecté(s)</div>
        </div>
        <span :class="running ? 'badge-ok' : (d.survey.status === 'ferme' ? 'badge-bad' : 'badge-open')" x-text="running ? 'Session en cours' : (d.survey.status === 'ferme' ? 'Session terminée' : 'Brouillon')"></span>
        <a href="{{ route('admin.surveys.screen', $survey) }}" target="_blank" class="btn-outline btn-sm">Ouvrir la projection</a>
        <a href="{{ route('admin.surveys.results', $survey) }}" class="btn-outline btn-sm">Résultats</a>
        <button type="button" class="btn-ok" x-show="!running" @click="act('start')" :disabled="busy" x-text="d.survey.status === 'ferme' ? 'Reprendre la session' : 'Démarrer la session'"></button>
        <button type="button" class="btn-bad" x-show="running" @click="confirm('Terminer la session ? Les participants ne pourront plus répondre.') && act('end')" :disabled="busy">Terminer la session</button>
    </div>

    <div role="alert" x-show="error" x-cloak class="rounded-[10px] bg-bad-soft px-4 py-3 text-sm font-bold text-bad-ink" x-text="error"></div>

    <div class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
        <div class="flex flex-col gap-4">
            <div class="panel flex flex-col gap-3 !p-5">
                <h3 class="text-lg font-extrabold text-navy">Question en cours</h3>
                <template x-if="!d.current"><p class="text-sm text-muted">Aucune question n'est affichée. Ouvrez-en une dans la liste ci-dessous, ou utilisez « Question suivante ».</p></template>
                <template x-if="d.current">
                    <div class="flex flex-col gap-3">
                        <div class="text-lg font-bold" x-text="d.current.text"></div>
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <span :class="d.current.status === 'ouverte' ? 'badge-ok' : 'badge-open'" x-text="statusLabel(d.current.status)"></span>
                            <b x-text="d.current.answers + ' réponse(s) sur ' + d.respondents"></b>
                            <span class="badge-open" x-show="d.current.results_shown">Résultats affichés aux participants</span>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" x-show="d.current.status === 'ouverte'" @click="act('close_item')" :disabled="busy || !running">Fermer la question</button>
                            <button type="button" class="btn btn-sm bg-brand text-white" x-show="!d.current.results_shown" @click="act('show_results')" :disabled="busy || !running">Afficher les résultats</button>
                            <button type="button" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" x-show="d.current.results_shown" @click="act('hide_results')" :disabled="busy || !running">Masquer les résultats</button>
                            <button type="button" class="btn btn-sm bg-ok text-white" @click="act('next')" :disabled="busy || !running">Question suivante →</button>
                        </div>
                        <div class="rounded-[10px] bg-[#f3f6fb] p-3">@include('admin._survey-live-results', ['big' => false])</div>
                        <p class="text-[13px] text-muted" x-show="d.current.type === 'texte'">Les réponses libres ne s'affichent pas ici : voyez la page Résultats (vous pouvez y masquer une réponse).</p>
                    </div>
                </template>
            </div>

            <div class="panel flex flex-col gap-2 !p-5">
                <h3 class="text-lg font-extrabold text-navy">Questions du sondage</h3>
                <template x-for="it in d.items" :key="it.id">
                    <div class="flex flex-wrap items-center gap-2 border-b border-[#eef1f6] py-2" :class="d.current && d.current.id === it.id ? 'bg-brand-soft/50' : ''">
                        <span class="chip" x-text="it.position + 1"></span>
                        <span class="min-w-[160px] flex-1 text-[15px] font-semibold" x-text="it.text"></span>
                        <span class="text-[13px] text-muted" x-text="statusLabel(it.status) + ' · ' + it.answers + ' rép.'"></span>
                        <button type="button" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" @click="act('open_item', it.id)" :disabled="busy || !running || (d.current && d.current.id === it.id && it.status === 'ouverte')" x-show="!(d.current && d.current.id === it.id && it.status === 'ouverte')" x-text="it.status === 'attente' ? 'Ouvrir' : 'Rouvrir'"></button>
                    </div>
                </template>
            </div>
        </div>

        <div class="panel flex flex-col gap-3 !p-5" x-show="d.survey.qa_enabled" x-cloak>
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="flex-1 text-lg font-extrabold text-navy">Questions du public <span class="chip" x-show="pendingCount" x-text="pendingCount + ' à valider'"></span></h3>
                <button type="button" class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" x-show="!d.survey.qa_locked" @click="act('qa_lock')" :disabled="busy">Fermer les questions</button>
                <button type="button" class="btn btn-sm bg-ok text-white" x-show="d.survey.qa_locked" @click="act('qa_unlock')" :disabled="busy">Rouvrir les questions</button>
            </div>
            <p class="text-sm text-muted" x-show="!d.qa.length">Aucune question du public pour le moment.</p>
            <template x-for="q in d.qa" :key="q.id">
                <div class="flex flex-col gap-2 rounded-[10px] border border-line p-3" :class="q.on_screen ? 'border-brand bg-brand-soft/50' : (q.status === 'repondue' ? 'opacity-60' : '')">
                    <div class="flex items-start gap-3"><b class="whitespace-nowrap rounded-md bg-brand-soft px-2 py-0.5 text-sm text-navy" x-text="'▲ ' + q.votes"></b><span class="flex-1 text-[15px]" x-text="q.text"></span></div>
                    <div class="flex flex-wrap items-center gap-1.5 text-[13px] text-muted"><span x-text="q.author || 'Anonyme'"></span><span class="badge-open" x-show="q.status === 'en_attente'">À valider</span><span class="badge-ok" x-show="q.status === 'repondue'">Répondue</span><span class="badge-open" x-show="q.on_screen">À l'écran</span></div>
                    <div class="flex flex-wrap gap-1.5">
                        <button type="button" class="btn btn-sm bg-ok text-white" x-show="q.status === 'en_attente'" @click="moderate(q.id, 'publish')" :disabled="busy">Publier</button>
                        <button type="button" class="btn btn-sm bg-brand text-white" x-show="!q.on_screen" @click="moderate(q.id, 'screen')" :disabled="busy">Mettre à l'écran</button>
                        <button type="button" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" x-show="q.on_screen" @click="moderate(q.id, 'unscreen')" :disabled="busy">Retirer de l'écran</button>
                        <button type="button" class="btn btn-sm border-[1.5px] border-line bg-white" x-show="q.status !== 'repondue' && q.status !== 'en_attente'" @click="moderate(q.id, 'answer')" :disabled="busy">Marquer répondue</button>
                        <button type="button" class="btn btn-sm border-[1.5px] border-line bg-white" x-show="q.status === 'repondue'" @click="moderate(q.id, 'unanswer')" :disabled="busy">Rouvrir</button>
                        <button type="button" class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" @click="moderate(q.id, 'hide')" :disabled="busy">Masquer</button>
                    </div>
                </div>
            </template>
            <p class="text-[13px] text-muted" x-show="d.qa_hidden"><span x-text="d.qa_hidden"></span> question(s) masquée(s).</p>
        </div>
    </div>
</div>
@endsection
