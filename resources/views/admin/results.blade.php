@extends('layouts.admin')

@section('content')
@php
    $headers = ['nom' => 'Nom', 'prenom' => 'Prénom', 'type' => 'Type', 'date' => 'Date', 'n' => 'Tentative', 'score' => 'Score', 'pct' => '%', 'statut' => 'Statut', 'duree' => 'Durée', 'mode' => 'Soumission', 'sorties' => 'Sorties'];
    $sortUrl = fn ($k) => route('admin.results', array_merge(request()->query(), ['sort' => $k, 'dir' => $sort === $k && $dir === 'asc' ? 'desc' : ($sort === $k ? 'asc' : (in_array($k, ['nom', 'prenom']) ? 'asc' : 'desc')), 'page' => null]));
    $dur = fn ($s) => intdiv($s, 60).' min '.str_pad((string) ($s % 60), 2, '0', STR_PAD_LEFT).' s';
@endphp

@include('admin._session-controls')

<form method="GET" action="{{ route('admin.results') }}" class="panel flex flex-wrap items-end gap-3">
    <div class="flex flex-[2_1_240px] flex-col gap-1.5">
        <label for="a-search" class="text-[13px] font-bold text-[#334155]">Rechercher un participant</label>
        <input id="a-search" type="search" name="q" placeholder="Nom ou prénom" value="{{ $filters['q'] }}" class="input-sm">
    </div>
    <div class="flex flex-[1_1_270px] flex-col gap-1.5">
        <label for="a-type" class="text-[13px] font-bold text-[#334155]">Type de test</label>
        <select id="a-type" name="type" class="input-sm">
            @foreach ($typeOptions as $v => $l)<option value="{{ $v }}" @selected($filters['type'] === $v)>{{ $l }}</option>@endforeach
        </select>
    </div>
    <div class="flex flex-[1_1_160px] flex-col gap-1.5">
        <label for="a-status" class="text-[13px] font-bold text-[#334155]">Statut</label>
        <select id="a-status" name="status" class="input-sm">
            @foreach (['all' => 'Tous', 'admis' => 'Admis', 'non' => 'Non admis', 'encours' => 'En cours'] as $v => $l)
                <option value="{{ $v }}" @selected($filters['status'] === $v)>{{ $l }}</option>
            @endforeach
        </select>
    </div>
    <div class="flex flex-[1_1_150px] flex-col gap-1.5">
        <label for="a-from" class="text-[13px] font-bold text-[#334155]">Du</label>
        <input id="a-from" type="date" name="from" value="{{ $filters['from'] }}" class="input-sm">
    </div>
    <div class="flex flex-[1_1_150px] flex-col gap-1.5">
        <label for="a-to" class="text-[13px] font-bold text-[#334155]">Au</label>
        <input id="a-to" type="date" name="to" value="{{ $filters['to'] }}" class="input-sm">
    </div>
    <input type="hidden" name="sort" value="{{ $sort }}"><input type="hidden" name="dir" value="{{ $dir }}">
    <button class="btn-primary min-h-[46px]">Filtrer</button>
    <a href="{{ route('admin.results') }}" class="btn min-h-[46px] border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand">Réinitialiser</a>
</form>

<div class="text-sm text-muted">{{ $attempts->total() }} {{ $attempts->total() > 1 ? 'tentatives' : 'tentative' }} · {{ $doneCount }} terminée{{ $doneCount > 1 ? 's' : '' }} au total</div>

<div class="overflow-x-auto rounded-[14px] border border-line bg-white">
    <table class="w-full min-w-[1040px] border-collapse text-sm">
        <thead>
            <tr class="bg-[#f3f6fb]">
                @foreach ($headers as $k => $label)
                    <th scope="col" aria-sort="{{ $sort === $k ? ($dir === 'asc' ? 'ascending' : 'descending') : 'none' }}" class="border-b border-line p-0 text-left">
                        <a href="{{ $sortUrl($k) }}" class="flex min-h-[46px] items-center whitespace-nowrap px-2 text-[13px] font-extrabold text-navy no-underline">{{ $label }} {{ $sort === $k ? ($dir === 'asc' ? '▲' : '▼') : '' }}</a>
                    </th>
                @endforeach
                <th scope="col" class="sticky right-0 border-b border-l border-line bg-[#f3f6fb] px-3 text-left text-[13px] font-extrabold text-navy">Actions</th>
            </tr>
        </thead>
        <tbody>
        @forelse ($attempts as $a)
            @php $done = $a->isDone(); @endphp
            <tr class="border-b border-[#eef1f6]">
                <td class="px-2 py-2.5 font-bold">{{ $a->participant?->nom ?? 'Anonyme' }}</td>
                <td class="px-2 py-2.5">{{ $a->participant?->prenom ?? '—' }}</td>
                <td class="whitespace-nowrap px-2 py-2.5"><span class="chip">{{ $a->typeLabel() }}</span></td>
                <td class="whitespace-nowrap px-2 py-2.5">{{ $a->started_at->format('d/m/Y H:i') }}</td>
                <td class="px-2 py-2.5">{{ $a->number }}</td>
                <td class="px-2 py-2.5 font-bold tabular-nums">{{ $done ? rtrim(rtrim(number_format((float) ($a->score), 2, ',', ''), '0'), ',').' / '.$a->total : '—' }}</td>
                <td class="px-2 py-2.5 tabular-nums">{{ $done ? $a->pct.' %' : '—' }}</td>
                <td class="px-2 py-2.5">
                    @if (! $done)<span class="badge-open">En cours</span>@elseif ($a->admis)<span class="badge-ok">Admis</span>@else<span class="badge-bad">Non admis</span>@endif
                </td>
                <td class="whitespace-nowrap px-2 py-2.5">{{ $done ? $dur($a->duration_sec) : '—' }}</td>
                <td class="px-2 py-2.5">{{ $done ? $a->modeLabel() : '—' }}</td>
                <td class="whitespace-nowrap px-2 py-2.5 tabular-nums">
                    @if ($done && $a->leave_count > 0)<span class="rounded-full bg-warn-soft px-2.5 py-0.5 text-xs font-extrabold text-warn-ink" title="Sorties de la page de {{ $a->away_seconds }} s au total">⚠ {{ $a->leave_count }}</span>@else<span class="text-muted">{{ $done ? '0' : '—' }}</span>@endif
                </td>
                <td class="sticky right-0 border-l border-line bg-white px-2 py-2 has-[details[open]]:z-20">{{-- toujours visible : le reste du tableau défile dessous --}}
                    <div class="flex w-[13.5rem] flex-wrap gap-1.5">
                        <a href="{{ route('admin.results.show', $a) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">Détail</a>
                        @if ($a->participant)
                            @include('admin._rename-participant', ['participant' => $a->participant])
                        @endif
                        @if ($done)
                            <a href="{{ route('admin.results.pdf', $a) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">PDF</a>
                            @if ($a->canHaveCertificate())
                                <a href="{{ route('admin.results.certificate', $a) }}" class="btn btn-sm border-[1.5px] border-ok bg-white text-ok-ink no-underline">Attestation</a>
                            @endif
                            @if (! $a->type->isTraining() && $a->participant)
                                <form method="POST" action="{{ route('admin.results.reinvite', $a) }}">@csrf
                                    <button class="btn btn-sm whitespace-nowrap bg-brand text-white">Nouvelle convocation</button>
                                </form>
                            @endif
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="12" class="px-4 py-8 text-center text-[15px] text-muted">Aucun résultat ne correspond à ces critères.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $attempts->links() }}
@endsection
