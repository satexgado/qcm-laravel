{{-- Commandes de session : temps pour tous, fin de tous les tests, verrouillage des départs. --}}
@php
    $openCount = \App\Models\Attempt::where('status', \App\Models\Attempt::OPEN)->count();
    $locked = \App\Models\Setting::startsLocked();
@endphp
<div class="panel flex flex-wrap items-center gap-3 !p-4 {{ $locked ? '!border-warn !bg-warn-soft' : '' }}">
    <div class="flex min-w-0 flex-[1_1_220px] flex-col">
        <strong class="text-base text-navy">Session en cours</strong>
        <span class="text-sm text-muted">{{ $openCount }} test(s) en cours{{ $locked ? ' · départs verrouillés' : '' }}</span>
    </div>

    <form method="POST" action="{{ route('admin.session.time') }}" class="flex items-center gap-1.5" onsubmit="return confirm('Ajouter ce temps à TOUS les tests en cours ?')">@csrf
        <label for="sc-min" class="text-[13px] font-bold text-[#334155]">Ajouter</label>
        <input id="sc-min" name="minutes" type="number" min="1" max="120" value="5" required class="input-sm !w-[72px]" aria-label="Minutes à ajouter à tous les tests en cours">
        <span class="text-[13px] text-muted">min à tous</span>
        <button class="btn btn-sm border-[1.5px] border-brand bg-white text-brand" @disabled($openCount === 0)>Ajouter</button>
    </form>

    <form method="POST" action="{{ route('admin.session.close') }}" onsubmit="return confirm('Terminer et noter les {{ $openCount }} test(s) en cours avec les réponses déjà données ?')">@csrf
        <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad" @disabled($openCount === 0)>Terminer tous les tests</button>
    </form>

    <form method="POST" action="{{ route('admin.session.lock') }}">@csrf
        <input type="hidden" name="locked" value="{{ $locked ? '0' : '1' }}">
        <button class="btn btn-sm {{ $locked ? 'bg-ok text-white' : 'border-[1.5px] border-[#c5cfdf] bg-white text-brand' }}">{{ $locked ? 'Déverrouiller les départs' : 'Verrouiller les nouveaux départs' }}</button>
    </form>
</div>
