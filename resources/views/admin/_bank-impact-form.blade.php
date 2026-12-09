{{-- Aperçu d'impact : ce qui va se passer AVANT toute suppression ou fusion. Utilisé en modale (fragment) et en page de secours.
     Variables : $plan, $carry, $error, $word, $cancel, $modal --}}
@php
    $pill = ['bad' => 'bg-bad-soft text-bad-ink', 'warn' => 'bg-warn-soft text-warn-ink', 'neutral' => 'bg-[#eef1f6] text-[#334155]'];
@endphp
<form method="POST" action="{{ route('admin.bank.apply') }}" class="flex flex-col gap-4" data-impact-form>
    @csrf
    @foreach ($carry as $k => $v)
        @if (is_array($v))
            @foreach ($v as $item)<input type="hidden" name="{{ $k }}[]" value="{{ $item }}">@endforeach
        @else
            <input type="hidden" name="{{ $k }}" value="{{ $v }}">
        @endif
    @endforeach

    <div class="flex flex-col gap-1">
        <h2 id="impact-title" class="text-xl font-extrabold text-navy">{{ $plan['title'] }}</h2>
        @if ($plan['intro'] !== '')<p class="text-sm text-muted">{{ $plan['intro'] }}</p>@endif
    </div>

    @if ($error)
        <div role="alert" class="rounded-[10px] border border-bad bg-bad-soft px-3.5 py-3 text-sm text-bad-ink">{{ $error }}</div>
    @endif

    @if ($plan['rows'])
        <ul class="flex list-none flex-col">
            @foreach ($plan['rows'] as $r)
                <li class="flex items-start gap-3 border-t border-[#eef1f6] py-2.5 text-sm leading-snug">
                    <span class="min-w-9 flex-none rounded-md px-2 py-0.5 text-center text-[13px] font-extrabold tabular-nums {{ $pill[$r['kind']] ?? $pill['neutral'] }}">{{ $r['n'] }}</span>
                    <span class="min-w-0 flex-1">{{ $r['label'] }}</span>
                </li>
            @endforeach
        </ul>
    @endif

    @if ($plan['blocked'])
        <div role="alert" class="rounded-[10px] border border-warn bg-warn-soft px-3.5 py-3 text-sm leading-snug text-warn-ink">{{ $plan['blocked'] }}</div>
    @else
        @if ($plan['backup'])
            <p class="flex items-center gap-2 text-sm text-muted"><span aria-hidden="true" class="text-ok-ink">✔</span> Une sauvegarde automatique est faite juste avant : vous pourrez tout restaurer depuis l'onglet Sauvegardes.</p>
        @endif
        @if ($plan['typed'])
            <div class="flex flex-col gap-1.5">
                <label for="imp-confirm" class="text-[13px] font-bold text-[#334155]">Pour confirmer, tapez <span class="font-mono">{{ $word }}</span></label>
                <input id="imp-confirm" name="confirm" autocomplete="off" required placeholder="{{ $word }}" data-autofocus class="input-sm font-mono sm:w-64">
            </div>
        @endif
    @endif

    <div class="flex flex-wrap gap-2.5">
        @unless ($plan['blocked'])
            <button class="btn min-h-[46px] border-[1.5px] border-bad bg-bad px-5 text-white" data-impact-confirm>{{ $plan['confirm'] }}</button>
        @endunless
        <a href="{{ $cancel }}" @if ($modal) @click.prevent="closeImpact()" @endif class="btn min-h-[46px] border-[1.5px] border-[#c5cfdf] bg-white px-5 text-brand no-underline">{{ $plan['blocked'] ? ($modal ? 'Fermer' : 'Retour à la banque') : 'Annuler' }}</a>
    </div>
</form>
