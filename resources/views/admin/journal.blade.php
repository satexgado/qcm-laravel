@extends('layouts.admin')

@section('content')
<div class="mx-auto flex w-full max-w-[1000px] flex-col gap-4">
    <form method="GET" action="{{ route('admin.journal') }}" class="panel flex flex-wrap items-end gap-3">
        <div class="flex flex-[1_1_260px] flex-col gap-1.5">
            <label for="j-action" class="text-[13px] font-bold text-[#334155]">Type d'action</label>
            <select id="j-action" name="action" class="input-sm" onchange="this.form.submit()">
                <option value="">Toutes</option>
                @foreach ($labels as $k => $l)<option value="{{ $k }}" @selected($action === $k)>{{ $l }}</option>@endforeach
            </select>
        </div>
        <span class="pb-2 text-sm text-muted">{{ $rows->count() }} ligne(s) (200 dernières au maximum)</span>
    </form>

    <div class="overflow-x-auto rounded-[14px] border border-line bg-white">
        <table class="w-full min-w-[760px] border-collapse text-sm">
            <thead><tr class="bg-[#f3f6fb] text-left text-[13px] font-extrabold text-navy"><th class="px-3 py-3">Date</th><th class="px-3 py-3">Formateur</th><th class="px-3 py-3">Action</th><th class="px-3 py-3">Concerne</th><th class="px-3 py-3">Détails</th><th class="px-3 py-3">Adresse</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr class="border-b border-[#eef1f6] align-top">
                    <td class="whitespace-nowrap px-3 py-2.5">{{ \Illuminate\Support\Carbon::parse($r->created_at)->format('d/m/Y H:i:s') }}</td>
                    <td class="px-3 py-2.5">{{ $r->user_name ?? '—' }}</td>
                    <td class="px-3 py-2.5 font-bold">{{ $labels[$r->action] ?? $r->action }}</td>
                    <td class="px-3 py-2.5">{{ $r->subject ?? '—' }}</td>
                    <td class="px-3 py-2.5 text-[13px] text-muted">@foreach ($r->details as $k => $v){{ str_replace('_', ' ', $k) }} : {{ is_scalar($v) ? $v : json_encode($v) }}@unless ($loop->last) · @endunless @endforeach</td>
                    <td class="whitespace-nowrap px-3 py-2.5 font-mono text-[13px]">{{ $r->ip }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="px-4 py-8 text-center text-muted">Aucune action enregistrée.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-[13px] text-muted">Le journal est en lecture seule ; il ne contient jamais de mot de passe.</p>
</div>
@endsection
