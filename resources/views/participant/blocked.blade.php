@extends('layouts.app')

@section('body')
<main class="flex flex-1 items-center justify-center px-4 py-8">
    <div class="card flex w-full max-w-[540px] flex-col gap-[18px] p-7">
        <div class="flex flex-col gap-2">
            <div class="text-sm font-semibold text-muted">{{ $participant->prenom }} {{ $participant->nom }}</div>
            <h1 class="text-2xl font-extrabold text-navy">Accès bloqué</h1>
        </div>
        <p role="alert" class="rounded-[10px] bg-bad-soft px-4 py-3.5 text-[17px] leading-normal text-[#7a1a12]">Vous avez déjà passé l'{{ $type->label() }}. Une nouvelle tentative doit être autorisée par le formateur.</p>
        <a href="{{ route('home') }}" class="btn-outline min-h-[50px] text-base">Retour à l'accueil</a>
    </div>
</main>
@endsection
