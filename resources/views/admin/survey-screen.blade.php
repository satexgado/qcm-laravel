@extends('layouts.app')

@section('title', $survey->title)

@section('body')
{{-- Projection plein écran : lecture seule, texte très grand. Interroge la route formateur toutes les 2 s (garde la session ouverte). --}}
<main class="flex min-h-screen flex-col bg-navy px-8 py-6 text-white"
      x-data="surveyScreen(@js(['initial' => $data, 'dataUrl' => route('admin.surveys.live.data', $survey)]))">
    <header class="flex items-center justify-between gap-6 text-xl text-[#c9d6ee]">
        <span class="font-bold" x-text="d.survey.title"></span>
        <span class="flex items-center gap-4">
            <span><span x-text="d.respondents"></span> participant(s)</span>
            <a href="{{ route('admin.surveys.pilot', $survey) }}" class="rounded-lg border border-white/40 px-3 py-1 text-sm text-white print:hidden">Pilotage</a>
        </span>
    </header>

    <section class="flex flex-1 flex-col items-center justify-center gap-8 py-8 text-center">
        <template x-if="onScreen">
            <div class="flex max-w-[1400px] flex-col items-center gap-6">
                <div class="text-2xl font-bold uppercase tracking-widest text-[#7fb0ff]">Question du public</div>
                <p class="text-6xl font-extrabold leading-tight" x-text="onScreen.text"></p>
                <div class="text-2xl text-[#c9d6ee]" x-text="(onScreen.author || 'Anonyme') + ' · ▲ ' + onScreen.votes"></div>
            </div>
        </template>

        <template x-if="!onScreen && d.current">
            <div class="flex w-full max-w-[1300px] flex-col items-center gap-8">
                <p class="text-6xl font-extrabold leading-tight" x-text="d.current.text"></p>
                <template x-if="d.current.status === 'ouverte' && !d.current.results_shown">
                    <div class="flex flex-col items-center gap-2"><div class="text-9xl font-extrabold" x-text="d.current.answers"></div><div class="text-3xl text-[#c9d6ee]" x-text="d.current.answers > 1 ? 'réponses' : 'réponse'"></div></div>
                </template>
                <template x-if="d.current.status !== 'ouverte' && !d.current.results_shown">
                    <div class="text-4xl font-bold text-[#c9d6ee]">Merci ! Les résultats arrivent…</div>
                </template>
                <div class="w-full text-left" x-show="d.current.results_shown">@include('admin._survey-live-results', ['big' => true])</div>
                <div class="text-2xl text-[#c9d6ee]" x-show="d.current.results_shown && d.results" x-text="d.results ? d.results.n + ' réponse(s)' : ''"></div>
            </div>
        </template>

        <template x-if="waiting">
            <div class="flex flex-col items-center gap-6">
                <h1 class="max-w-[1200px] text-6xl font-extrabold leading-tight" x-text="d.survey.title"></h1>
                <div class="text-3xl text-[#c9d6ee]" x-text="d.survey.status === 'ouvert' ? 'La session va commencer…' : (d.survey.status === 'ferme' ? 'Merci de votre participation !' : 'Session non démarrée')"></div>
            </div>
        </template>
    </section>

    <footer class="flex items-center justify-center gap-8 rounded-2xl bg-white/10 px-8 py-4">
        @if ($qr)<div class="h-36 w-36 shrink-0 rounded-lg bg-white p-2 [&>svg]:h-full [&>svg]:w-full" role="img" aria-label="QR code pour rejoindre">{!! $qr !!}</div>@endif
        <div class="flex flex-col gap-1 text-left">
            <div class="text-2xl text-[#c9d6ee]">Rejoignez sur votre téléphone</div>
            @if ($joinUrl)<div class="font-mono text-4xl font-bold">{{ preg_replace('#^https?://#', '', $joinUrl) }}</div>@endif
            <div class="text-2xl">ou saisissez le code <b class="font-mono text-5xl tracking-[0.2em]">{{ $survey->join_code }}</b></div>
        </div>
    </footer>
    <div role="alert" x-show="error" x-cloak class="fixed bottom-4 right-4 rounded-lg bg-bad px-4 py-2 text-sm font-bold" x-text="error"></div>
</main>
@endsection
