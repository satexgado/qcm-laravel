{{-- Récapitulatif (grille + liste). Utilisé dans la barre latérale (desktop) et le tiroir (mobile). --}}
<div class="flex flex-col gap-3 border-b border-[#e5eaf2] p-4">
    <div class="flex items-baseline justify-between gap-2">
        <h2 class="text-lg font-extrabold text-navy">Récapitulatif</h2>
        <span class="text-sm text-muted"><span x-text="answered"></span> / <span x-text="total"></span> répondues</span>
    </div>
    <div class="flex flex-wrap gap-3 text-[13px] text-[#334155]">
        <span class="flex items-center gap-1.5"><span class="size-3.5 rounded bg-brand"></span>Répondue</span>
        <span class="flex items-center gap-1.5"><span class="size-3.5 rounded border-2 border-[#9aa8bf] bg-white"></span>Non répondue</span>
        <span class="flex items-center gap-1.5"><span class="size-3.5 rounded border-2 border-warn bg-warn-soft"></span>À revoir</span>
    </div>
    <div class="grid grid-cols-5 gap-2">
        <template x-for="(r, i) in questions" :key="r.id">
            <button type="button" @click="go(i)"
                    :aria-label="'Question ' + (i + 1) + ' : ' + (flags[r.id] ? 'à revoir' : has(r) ? 'répondue' : 'non répondue') + (i === cur ? ' (question actuelle)' : '')"
                    class="h-11 cursor-pointer rounded-lg border-2 text-[15px] font-bold"
                    :class="[
                        flags[r.id] ? 'border-warn bg-warn-soft text-warn-ink' : has(r) ? 'border-brand bg-brand text-white' : 'border-[#9aa8bf] bg-white text-ink',
                        i === cur ? 'shadow-[0_0_0_3px_#7fb2ff]' : ''
                    ]" x-text="i + 1"></button>
        </template>
    </div>
</div>
<div class="flex-1 overflow-y-auto">
    <template x-for="(r, i) in questions" :key="'row' + r.id">
        <button type="button" @click="go(i)"
                class="flex w-full cursor-pointer items-start gap-2.5 border-b border-[#eef1f6] px-[18px] py-2.5 text-left text-ink"
                :class="i === cur ? 'bg-[#eef3fb]' : 'bg-white'">
            <span class="w-[26px] flex-none text-sm font-extrabold text-navy" x-text="i + 1"></span>
            <span class="flex min-w-0 flex-1 flex-col gap-[3px]">
                <span class="text-sm leading-snug" x-text="short(r)"></span>
                <span class="text-[13px] font-semibold leading-snug" :class="has(r) ? 'text-brand' : 'text-[#5b6577]'" x-text="answerText(r)"></span>
                <span x-show="flags[r.id]" class="text-xs font-bold text-[#8a4b00]">À revoir</span>
            </span>
        </button>
    </template>
</div>
<div class="border-t border-[#e5eaf2] p-4">
    <button type="button" @click="confirm = true; drawer = false" class="btn-ok min-h-[52px] w-full text-base">Terminer le QCM</button>
</div>
