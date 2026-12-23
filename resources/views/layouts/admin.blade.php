@extends('layouts.app')

@section('body')
@php
    $tabs = ['admin.results' => 'Résultats', 'admin.live' => 'En direct', 'admin.invitations' => 'Convocations', 'admin.surveys' => 'Sondages', 'admin.stats' => 'Statistiques', 'admin.bank' => 'Banque de questions', 'admin.backups' => 'Sauvegardes', 'admin.accounts' => 'Comptes', 'admin.journal' => 'Journal', 'admin.settings' => 'Réglages'];
@endphp
<header class="bg-navy text-white">
    <div class="mx-auto flex max-w-[1280px] flex-wrap items-center gap-3 p-4">
        <div class="flex flex-[1_1_240px] flex-col gap-0.5">
            <div class="text-xs font-semibold uppercase tracking-[0.06em] text-[#c9d6ee]">{{ \App\Models\Setting::get('title') }}</div>
            <h1 class="text-[22px] font-extrabold">Espace formateur</h1>
        </div>
        <div class="flex flex-wrap gap-2">
            {{-- Pas d'« Actualiser » sur une page rendue par un POST (aperçu d'impact) : recharger rejouerait l'action. --}}
            @unless (View::hasSection('no-refresh'))<a href="{{ url()->current() }}" class="btn min-h-11 rounded-[10px] border-[1.5px] border-white/50 text-sm text-white" onclick="location.reload();return false;">Actualiser</a>@endunless
            <a href="{{ route('room') }}" target="_blank" class="btn min-h-11 rounded-[10px] border-[1.5px] border-white/50 text-sm text-white">Page Salle</a>
            <a href="{{ route('admin.export', array_filter(['type' => request('type')])) }}" class="btn min-h-11 rounded-[10px] bg-white text-sm text-navy">Exporter Excel</a>
            <form method="POST" action="{{ route('admin.logout') }}">@csrf
                <button class="btn min-h-11 rounded-[10px] border-[1.5px] border-white/50 text-sm text-white">Déconnexion</button>
            </form>
        </div>
    </div>
    <nav role="tablist" class="mx-auto flex max-w-[1280px] gap-1 overflow-x-auto px-4 min-[700px]:flex-wrap min-[700px]:overflow-visible">
        @foreach ($tabs as $route => $label)
            @php $on = request()->routeIs($route) || ($route === 'admin.surveys' && request()->routeIs('admin.surveys.*')) || ($route === 'admin.results' && request()->routeIs('admin.results.show')); @endphp
            <a href="{{ route($route) }}" role="tab" aria-selected="{{ $on ? 'true' : 'false' }}"
               class="flex min-h-12 flex-none items-center rounded-t-[10px] px-4 text-[15px] font-bold no-underline {{ $on ? 'bg-page text-navy' : 'text-[#dce5f5] hover:bg-white/10' }}">{{ $label }}</a>
        @endforeach
    </nav>
</header>
<div x-data="roomWatch" x-show="changed" x-cloak role="alert" class="bg-bad px-4 py-3 text-center text-[15px] font-bold text-white">
    ⚠ L'adresse du serveur a changé : les participants déjà connectés peuvent perdre la connexion. Nouvelle adresse : <span x-text="url" class="underline"></span>
    <a href="{{ route('room') }}" target="_blank" class="ml-3 text-white underline">Ouvrir la page Salle</a>
    <button type="button" @click="ack()" class="ml-3 rounded-lg border border-white/70 px-3 py-1 text-sm">C'est noté</button>
</div>
<main class="mx-auto flex w-full max-w-[1280px] flex-1 flex-col gap-4 px-4 pb-12 pt-5">
    @yield('content')
</main>
@endsection
