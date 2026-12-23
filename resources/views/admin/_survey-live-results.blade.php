{{-- Résultats de la question en cours (Alpine : d.results). $big = projection (texte plus grand). --}}
@php $big = $big ?? false; @endphp
<div class="flex flex-col {{ $big ? 'gap-5' : 'gap-2.5' }}" x-show="d.results">
    <template x-if="d.results && d.results.options">
        <div class="flex flex-col {{ $big ? 'gap-4' : 'gap-2.5' }}">
            <template x-for="o in d.results.options" :key="o.id">
                <div class="flex flex-col gap-1">
                    <div class="flex justify-between gap-3 {{ $big ? 'text-3xl' : 'text-[15px]' }}"><span x-text="o.label"></span><b class="whitespace-nowrap" x-text="o.count + ' · ' + o.pct + ' %'"></b></div>
                    <div class="{{ $big ? 'h-6' : 'h-3' }} rounded-full {{ $big ? 'bg-white/15' : 'bg-brand-soft' }}"><div class="{{ $big ? 'h-6' : 'h-3' }} rounded-full {{ $big ? 'bg-[#7fb0ff]' : 'bg-brand' }} transition-all duration-500" :style="`width:${o.pct}%`"></div></div>
                </div>
            </template>
        </div>
    </template>
    <template x-if="d.results && d.results.dist">
        <div class="flex flex-col gap-3">
            <div class="flex items-end gap-2 {{ $big ? 'h-56' : 'h-28' }}">
                <template x-for="(c, k) in d.results.dist" :key="k">
                    <div class="flex h-full flex-1 flex-col items-center justify-end gap-1">
                        <span class="{{ $big ? 'text-2xl' : 'text-xs' }} font-bold" x-text="c"></span>
                        <div class="w-full rounded-t-md {{ $big ? 'bg-[#7fb0ff]' : 'bg-brand' }} transition-all duration-500" :style="`height:${Math.max(4, d.results.n ? c / Math.max(...d.results.dist, 1) * 100 : 4)}%`"></div>
                        <span class="{{ $big ? 'text-2xl' : 'text-sm' }} font-extrabold" x-text="k + 1"></span>
                    </div>
                </template>
            </div>
            <div class="{{ $big ? 'text-3xl' : 'text-[15px]' }} font-bold" x-show="d.results.avg !== null" x-text="'Moyenne : ' + String(d.results.avg).replace('.', ',')"></div>
        </div>
    </template>
    <template x-if="d.results && d.results.words">
        <div class="flex flex-wrap items-baseline justify-center gap-x-5 gap-y-2">
            <template x-for="w in d.results.words" :key="w.word">
                <span class="font-extrabold leading-tight" :style="`font-size:${cloudSize(w)}px`" x-text="w.word" :title="w.count + ' fois'"></span>
            </template>
            <span class="text-muted" x-show="!d.results.words.length">Aucun mot pour le moment.</span>
        </div>
    </template>
</div>
