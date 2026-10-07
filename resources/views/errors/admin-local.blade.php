@extends('layouts.app')

@section('title', 'Espace formateur')

@section('body')
<main class="flex flex-1 items-center justify-center px-4 py-8">
    <div class="card flex w-full max-w-[560px] flex-col gap-4 p-7">
        <h1 class="text-2xl font-extrabold text-navy">Espace réservé au PC serveur</h1>
        <p class="rounded-[10px] bg-warn-soft px-4 py-3.5 text-[17px] leading-normal text-warn-ink">
            Par sécurité, l'espace formateur ne s'ouvre que sur l'ordinateur qui héberge le QCM.
        </p>
        <p class="text-[15px] leading-normal text-muted">
            Vous êtes participant ? Retournez à l'accueil pour passer votre évaluation ou vous entraîner.<br>
            Vous êtes formateur ? Ouvrez cette page sur le PC serveur (ou désactivez cette protection dans <em>Réglages</em>, depuis ce PC).
        </p>
        <a href="{{ route('home') }}" class="btn-primary min-h-[50px] text-base">Retour à l'accueil</a>
    </div>
</main>
@endsection