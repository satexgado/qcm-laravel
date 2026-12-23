@extends('layouts.app')

@section('body')
<div x-data="quiz(@js($config))" class="qcm-touch flex min-h-screen flex-col">
    <header class="sticky top-0 z-20 bg-navy text-white shadow-[0_2px_10px_rgba(8,20,45,0.25)]">
        <div class="mx-auto flex max-w-[1220px] items-center gap-3 px-4 py-1.5 min-[900px]:py-2.5">
            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <div class="hidden truncate text-xs font-semibold uppercase tracking-[0.06em] text-[#c9d6ee] min-[900px]:block">{{ \App\Models\Setting::get('title') }} · {{ $attempt->typeLabel() }}</div>
                <div class="text-[17px] font-bold">Question <span x-text="cur + 1"></span> / <span x-text="total"></span></div>
                <div class="truncate text-xs font-semibold" :class="syncTone" role="status" aria-live="polite" x-text="syncLabel"></div>
            </div>
            <div role="timer" :aria-label="'Temps restant ' + clock"
                 class="flex flex-col items-center rounded-[10px] px-3 py-1 min-[900px]:px-3.5 min-[900px]:py-1.5"
                 :class="tone === 'danger' ? 'bg-[#dc2626] text-white' : tone === 'warn' ? 'bg-[#f59e0b] text-[#1f1300]' : 'bg-white/10 text-white'">
                <span x-show="!isMobile" class="text-[11px] font-bold uppercase tracking-wide" x-text="timerHint"></span>
                <span class="text-2xl font-extrabold leading-tight tabular-nums" x-text="clock"></span>
            </div>
            <button x-show="isMobile" x-cloak type="button" @click="drawer = true" aria-label="Ouvrir le récapitulatif"
                    class="min-h-11 cursor-pointer rounded-[10px] border-[1.5px] border-white/50 px-3.5 text-[15px] font-bold">Récap.</button>
        </div>
        <div class="h-[5px] bg-white/20"><div class="h-[5px] bg-[#8db8ff]" :style="{ width: ((cur + 1) / total * 100) + '%' }"></div></div>
        {{-- Annulation d'un changement de réponse (superposée : n'ajoute aucun décalage de mise en page sous le doigt) --}}
        <div x-show="undo" x-cloak role="status" class="absolute inset-x-0 top-full flex items-center justify-between gap-3 border-b border-warn bg-[#fff4e0] px-4 py-2 text-[15px] font-semibold text-warn-ink shadow-md">
            <span>Réponse modifiée</span>
            <button type="button" @click="undoAnswer()" class="min-h-11 cursor-pointer rounded-[10px] border-2 border-warn bg-white px-4 font-bold text-warn-ink">Annuler le changement</button>
        </div>
    </header>

    <div x-show="syncState === 'offline' && !expired" x-cloak role="alert" class="border-b border-warn bg-[#fff4e0] px-4 py-2 text-center text-sm font-semibold text-warn-ink">
        Hors connexion — continuez à répondre : vos réponses sont gardées sur cet appareil et seront envoyées dès que le réseau revient.
    </div>
    <div x-show="expired" x-cloak role="alert" class="border-b border-bad bg-bad-soft px-4 py-2 text-center text-sm font-semibold text-bad-ink">
        Le temps est écoulé — envoi de vos réponses en cours…
    </div>

    <div class="mx-auto flex w-full max-w-[1220px] flex-1 items-start gap-6 px-4 pb-10 pt-5">
        <section class="flex min-w-0 flex-1 flex-col gap-4">
            <div class="flex flex-col gap-4 rounded-2xl border border-line bg-white p-6 shadow-[0_8px_24px_rgba(15,27,51,0.06)]">
                <div class="flex flex-wrap items-center justify-between gap-2.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="rounded-md bg-brand-soft px-2.5 py-[5px] text-[13px] font-bold text-navy" x-text="q.typeLabel"></span>
                        <span class="text-[13px] text-muted" x-text="q.theme"></span>
                    </div>
                    <button type="button" @click="toggleFlag()" :disabled="expired" :aria-pressed="!!flags[q.id]"
                            class="min-h-11 cursor-pointer rounded-[10px] border-2 px-3.5 text-sm font-bold"
                            :class="flags[q.id] ? 'border-warn bg-warn-soft text-warn-ink' : 'border-[#c5cfdf] bg-white text-[#334155]'"
                            x-text="flags[q.id] ? 'Marquée « À revoir »' : 'Marquer « À revoir »'"></button>
                </div>
                <h2 id="q-title" class="text-[22px] font-bold leading-[1.45] text-pretty" x-text="q.text"></h2>
                <div x-show="isMulti" class="-mt-1.5 flex flex-col gap-0.5">
                    <p class="text-[15px] font-bold text-brand">Plusieurs réponses possibles</p>
                    <p class="text-[13px] leading-snug text-muted">Chaque bonne réponse cochée rapporte une part du point ; chaque mauvaise réponse cochée en retire une part.</p>
                </div>
                <div role="group" aria-labelledby="q-title" class="flex flex-col gap-3.5">
                    <template x-for="(o, k) in q.options" :key="q.id + '-' + o.id">
                        <button type="button" @click="select(o.id)" :disabled="expired" :aria-pressed="isSel(o.id)"
                                class="flex min-h-[60px] w-full cursor-pointer items-center gap-3.5 rounded-xl border-2 px-4 py-3 text-left text-[17px] leading-snug text-ink"
                                :class="isSel(o.id) ? 'border-brand bg-[#eaf1fd]' : 'border-[#c5cfdf] bg-white'">
                            <span class="flex size-7 flex-none items-center justify-center border-2 text-[15px] font-extrabold text-white"
                                  :class="[isMulti ? 'rounded-md' : 'rounded-full', isSel(o.id) ? 'border-brand bg-brand' : 'border-[#7d8ba5] bg-white']"
                                  x-text="isSel(o.id) ? '✓' : ''"></span>
                            <span class="flex-none font-bold text-muted" x-text="letter(k) + '.'"></span>
                            <span class="flex-1" x-text="o.label"></span>
                        </button>
                    </template>
                </div>
            </div>

            {{-- Sur téléphone, la navigation reste à portée de pouce même quand les réponses sont longues --}}
            <div class="mt-2 flex gap-4 max-[899px]:sticky max-[899px]:bottom-0 max-[899px]:z-10 max-[899px]:-mx-4 max-[899px]:border-t max-[899px]:border-line max-[899px]:bg-page max-[899px]:px-4 max-[899px]:py-3 max-[899px]:pb-[calc(0.75rem+env(safe-area-inset-bottom))]">
                <button type="button" @click="go(cur - 1)" :disabled="cur === 0" class="btn-outline min-h-14 w-[35%] flex-none text-[17px]">← Préc.</button>
                <button x-show="cur < total - 1" type="button" @click="go(cur + 1)" class="btn-primary min-h-14 flex-1 text-[17px]">Suivant →</button>
                {{-- Dernière question : jamais « Terminer » à la place de « Suivant » sur mobile (on passe par le récapitulatif) --}}
                <button x-show="cur === total - 1 && isMobile" x-cloak type="button" @click="review()" class="btn-primary min-h-14 flex-1 text-[17px]">Relire avant de terminer</button>
                <button x-show="cur === total - 1 && !isMobile" x-cloak type="button" @click="openConfirm()" class="btn-ok min-h-14 flex-1 text-[17px]">Terminer le QCM</button>
            </div>
        </section>

        <aside x-show="!isMobile" aria-label="Récapitulatif"
               class="sticky top-24 flex max-h-[calc(100vh-116px)] w-[340px] flex-none flex-col overflow-hidden rounded-2xl border border-line bg-white shadow-[0_8px_24px_rgba(15,27,51,0.06)]">
            @include('participant._recap')
        </aside>
    </div>

    {{-- Tiroir mobile --}}
    <div x-show="isMobile && drawer" x-cloak class="fixed inset-0 z-50 flex justify-end">
        <div @click="drawer = false" class="absolute inset-0 bg-[rgba(8,20,45,0.55)]"></div>
        <div role="dialog" aria-modal="true" aria-label="Récapitulatif" class="relative flex h-full w-[90%] max-w-[420px] flex-col bg-white shadow-[-8px_0_30px_rgba(8,20,45,0.3)]">
            <button type="button" @click="drawer = false" aria-label="Fermer" class="absolute right-3 top-3 z-10 size-12 cursor-pointer rounded-[10px] border-[1.5px] border-[#c5cfdf] bg-white text-[22px]">✕</button>
            <div class="flex min-h-0 flex-1 flex-col pt-14">@include('participant._recap')</div>
        </div>
    </div>

    {{-- Confirmation --}}
    <div x-show="confirm" x-cloak class="fixed inset-0 z-[60] flex items-center justify-center bg-[rgba(8,20,45,0.55)] p-4">
        <div role="alertdialog" aria-modal="true" aria-labelledby="cf-title" class="flex w-full max-w-[460px] flex-col gap-4 rounded-2xl bg-white p-6 shadow-2xl">
            <h2 id="cf-title" class="text-[21px] font-extrabold text-navy">Terminer le QCM ?</h2>
            <p x-show="unanswered > 0" class="rounded-[10px] bg-warn-soft px-3.5 py-3 text-base leading-normal text-warn-ink"
               x-text="unanswered === 1 ? 'Il reste 1 question sans réponse. Elle comptera 0 point.' : 'Il reste ' + unanswered + ' questions sans réponse. Elles compteront 0 point.'"></p>
            <p x-show="unanswered === 0" class="text-base leading-normal text-[#334155]">Vous avez répondu à toutes les questions.</p>
            <p class="text-[15px] leading-normal text-muted">Après validation, vos réponses ne pourront plus être modifiées.</p>
            <div class="flex flex-col gap-4">
                <button type="button" @click="confirm = false" class="btn-primary min-h-[56px] w-full text-base">Revenir au QCM</button>
                <button type="button" @click="finish('manuel')" :disabled="submitting || confirmWait > 0" class="btn-ok min-h-[52px] w-full text-base"
                        x-text="confirmWait > 0 ? 'Valider définitivement (' + confirmWait + ')' : 'Valider définitivement'"></button>
            </div>
        </div>
    </div>

    <div x-show="toast" x-cloak role="status" x-text="toast"
         class="fixed top-[5.5rem] left-1/2 z-[80] w-max max-w-[calc(100%-2rem)] -translate-x-1/2 rounded-xl bg-ink px-4 py-3 text-[15px] font-semibold text-white shadow-xl"></div>
</div>
@endsection
