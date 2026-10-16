@extends('layouts.admin')

@section('content')
@php
    $badge = [
        'new' => ['Nouvelle', 'bg-ok-soft text-ok-ink'], 'changed' => ['Modifiée', 'bg-brand-soft text-navy'], 'unchanged' => ['Inchangée', 'bg-[#eef1f6] text-muted'],
        'error' => ['Erreur', 'bg-bad-soft text-bad-ink'], 'refused' => ['Refusée', 'bg-warn-soft text-warn-ink'],
    ];
    $q = ['show' => $show];
@endphp
<div class="mx-auto flex w-full max-w-[1100px] flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h2 class="text-xl font-extrabold text-navy">Aperçu de l'import</h2>
            <p class="text-sm text-muted">{{ $file }} · {{ $total }} ligne(s) · <strong>rien n'est encore enregistré</strong> (aperçu valable 30 minutes)</p>
        </div>
        <a href="{{ route('admin.bank.import') }}" class="btn min-h-11 border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand no-underline">Abandonner</a>
    </div>

    @if (session('status'))<div role="status" class="rounded-[10px] bg-brand-soft px-4 py-3 text-sm font-semibold text-navy">{{ session('status') }}</div>@endif

    <div class="grid grid-cols-2 gap-2.5 sm:grid-cols-5">
        @foreach ([['new', $counts['new']], ['changed', $counts['changed']], ['unchanged', $counts['unchanged']], ['error', $counts['error']], ['refused', $counts['refused']]] as [$k, $n])
            <div class="rounded-[12px] px-3 py-2.5 {{ $badge[$k][1] }}"><div class="text-2xl font-extrabold tabular-nums">{{ $n }}</div><div class="text-[13px] font-bold">{{ $badge[$k][0] }}{{ $n > 1 && $k !== 'unchanged' ? 's' : '' }}</div></div>
        @endforeach
    </div>

    @if ($unknownThemes)
        <form method="POST" action="{{ route('admin.bank.import.settings', $token) }}" class="panel flex flex-wrap items-center gap-3 !p-4 text-sm">
            @csrf
            <label class="flex cursor-pointer items-center gap-2.5 font-bold">
                <input type="checkbox" name="allow_new_themes" value="1" @checked($allowNewThemes) onchange="this.form.submit()" class="size-[22px] cursor-pointer accent-brand">
                Créer les nouveaux thèmes
            </label>
            <span class="text-muted">Thème(s) absent(s) de la banque : {{ implode(' · ', array_map(fn ($t) => '« '.$t.' »', $unknownThemes)) }}. Vérifiez qu'il ne s'agit pas d'une faute de frappe.</span>
        </form>
    @endif

    <div class="panel flex flex-wrap items-center gap-3 !p-4">
        <form method="POST" action="{{ route('admin.bank.import.apply', $token) }}" class="flex flex-wrap items-center gap-3"
              onsubmit="return confirm('Enregistrer {{ $counts['apply'] }} question(s) dans la banque ? Une sauvegarde sera faite avant.')">
            @csrf
            <button class="btn-ok min-h-[48px] px-6" @disabled($counts['apply'] === 0)>Enregistrer {{ $counts['apply'] }} question(s)</button>
        </form>
        <span class="min-w-0 flex-[1_1_300px] text-[13px] leading-snug text-muted">
            Seules les lignes <strong>nouvelles</strong> ou <strong>modifiées</strong> et valides sont enregistrées ({{ $counts['excluded'] }} exclue(s) à la main). Les lignes en erreur ou refusées sont ignorées : corrigez-les ci-dessous avec « Modifier ».
        </span>
    </div>

    <nav class="flex flex-wrap gap-1.5 text-sm" aria-label="Filtrer les lignes">
        @foreach (['todo' => 'À traiter', 'problems' => 'Erreurs et refus', 'all' => 'Toutes ('.$total.')'] as $k => $l)
            <a href="{{ route('admin.bank.import.preview', ['token' => $token, 'show' => $k]) }}" class="rounded-full px-3.5 py-1.5 font-bold no-underline {{ $show === $k ? 'bg-navy text-white' : 'border border-[#c5cfdf] bg-white text-brand' }}">{{ $l }}</a>
        @endforeach
    </nav>

    <div class="flex flex-col gap-2.5">
        @forelse ($rows as $r)
            @php $ev = $r['ev']; $d = $r['data']; [$bl, $bc] = $badge[$ev['status']]; @endphp
            <article id="ligne-{{ $r['n'] }}" class="flex flex-col gap-2 rounded-[14px] border border-line bg-white p-4 {{ $r['exclude'] ? 'opacity-50' : '' }}">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-[13px] text-muted">Ligne {{ $r['n'] }}</span>
                    <strong class="text-sm text-navy">{{ $d['code'] ?: '(nouveau code)' }}</strong>
                    <span class="rounded-full px-2.5 py-0.5 text-xs font-extrabold {{ $bc }}">{{ $bl }}</span>
                    @if ($r['exclude'])<span class="rounded-full bg-[#eef1f6] px-2.5 py-0.5 text-xs font-extrabold text-muted">Exclue</span>@endif
                    @if ($ev['changes'])<span class="text-[13px] text-muted">Modifié : {{ implode(', ', $ev['changes']) }}</span>@endif
                    <span class="flex-1"></span>
                    <form method="POST" action="{{ route('admin.bank.import.row', ['token' => $token, 'n' => $r['n'], 'show' => $show]) }}">@csrf
                        <input type="hidden" name="action" value="toggle">
                        <button class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-brand">{{ $r['exclude'] ? 'Inclure' : 'Exclure' }}</button>
                    </form>
                </div>
                <div class="text-[15px] font-semibold leading-snug">{{ $d['text'] ?: '(question vide)' }}</div>
                <ul class="flex list-none flex-col gap-0.5">
                    @foreach ($d['options'] as $i => $o)
                        <li class="text-sm leading-snug {{ $o['correct'] ? 'font-bold text-ok-ink' : 'text-[#334155]' }}">{{ $o['correct'] ? '✓' : '·' }} {{ chr(65 + $i) }}. {{ $o['label'] }}</li>
                    @endforeach
                </ul>
                @if ($ev['messages'])
                    <ul class="list-disc rounded-[10px] bg-bad-soft py-2 pl-7 pr-3 text-sm text-bad-ink">@foreach ($ev['messages'] as $m)<li>{{ $m }}</li>@endforeach</ul>
                @endif

                <details class="rounded-[10px] border border-line" @if ($edit === $r['n']) open @endif>
                    <summary class="cursor-pointer select-none px-3.5 py-2.5 text-sm font-bold text-brand">Modifier cette ligne</summary>
                    <form method="POST" action="{{ route('admin.bank.import.row', ['token' => $token, 'n' => $r['n'], 'show' => $show]) }}" class="flex flex-col gap-4 border-t border-line p-4">
                        @csrf
                        <input type="hidden" name="action" value="save">
                        @include('admin._question-fields', ['d' => $d, 'themes' => $themes, 'asked' => $ev['question_id'] ? app(\App\Services\QuestionBank::class)->usage(\App\Models\Question::find($ev['question_id']))['asked'] : 0, 'open' => 0, 'withCode' => true, 'uid' => 'r'.$r['n']])
                        <label class="flex cursor-pointer items-center gap-2.5 text-sm font-bold"><input type="checkbox" name="exclude" value="1" @checked($r['exclude']) class="size-[22px] accent-brand"> Exclure cette ligne de l'import</label>
                        <div class="flex flex-wrap gap-2">
                            <button class="btn-primary min-h-[44px] px-5">Mettre à jour l'aperçu</button>
                            <button class="btn min-h-[44px] border-[1.5px] border-[#c5cfdf] bg-white px-5 text-brand" formaction="{{ route('admin.bank.import.row', ['token' => $token, 'n' => $r['n'], 'show' => $show]) }}" name="action" value="reset" formnovalidate>Revenir au contenu du fichier</button>
                        </div>
                    </form>
                </details>
            </article>
        @empty
            <div class="panel text-center text-muted">Aucune ligne dans cette vue.</div>
        @endforelse
    </div>
    {{ $rows->links() }}
</div>
@endsection
