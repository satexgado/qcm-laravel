@extends('layouts.app')

@section('body')
<main class="flex flex-1 flex-col items-center justify-center gap-4 px-4 py-8">
    <div class="card w-full max-w-[600px] overflow-hidden">
        <div class="flex flex-col gap-1.5 bg-navy px-7 pb-6 pt-7 text-white">
            <div class="text-[13px] font-semibold uppercase tracking-[0.08em] text-[#c9d6ee]">QCM d'évaluation</div>
            <h1 class="text-[28px] font-extrabold leading-tight">{{ \App\Models\Setting::get('title') }}</h1>
        </div>

        <div class="flex flex-col gap-5 p-7">
            @if ($error)
                <div role="alert" class="field-err text-base">{{ $error }}</div>
                <a href="{{ route('home') }}" class="btn-outline min-h-[52px] text-base">Retour à l'accueil</a>
            @else
                <div>
                    <h2 class="text-2xl font-extrabold text-navy">Bonjour {{ $invitation->participant->fullName() }}</h2>
                    <p class="mt-1 text-[15px] text-muted">{{ $invitation->type->label() }} · {{ $invitation->type->questions() }} questions · {{ $invitation->type->durationMin() }} min</p>
                </div>
                <form method="POST" action="{{ route('evaluation.start') }}" class="flex flex-col gap-3">
                    @csrf
                    <input type="hidden" name="code" value="{{ $invitation->code }}">
                    <button type="submit" class="btn-primary min-h-[56px] text-lg">{{ $resume ? 'Reprendre mon évaluation' : "Commencer l'évaluation" }}</button>
                </form>
                @unless ($resume)
                    <div class="rounded-[10px] bg-[#f3f6fb] px-3.5 py-3 text-sm leading-normal text-muted">Le chronomètre démarre dès que vous appuyez sur « Commencer ». Ce n'est pas vous ? Ne continuez pas et prévenez le formateur.</div>
                @endunless
            @endif
        </div>
    </div>
</main>
@endsection
