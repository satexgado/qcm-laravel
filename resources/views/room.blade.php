@extends('layouts.app')

@section('title', 'Salle — '.$title)

@section('body')
<style>@media print { @page { size: A4; margin: 14mm; } html, body { background: #fff !important; } }</style>
<main x-data="roomPage(@js($state))" class="flex min-h-screen flex-col items-center justify-center gap-7 bg-navy px-6 py-10 text-white print:min-h-0 print:justify-start print:bg-white print:py-0 print:text-black">

    {{-- Alerte : l'adresse n'est plus celle qui a été annoncée --}}
    <div x-show="changed" x-cloak role="alert" class="w-full max-w-5xl rounded-2xl bg-bad px-6 py-4 text-center text-xl font-extrabold text-white print:hidden">
        ⚠ L'adresse du serveur a changé ! Nouvelle adresse : <span x-text="host"></span>
        <span class="block text-base font-semibold" x-show="announced">Les participants déjà connectés avaient reçu : <span x-text="announced"></span></span>
    </div>
    <div x-show="lost" x-cloak role="status" class="print:hidden w-full max-w-5xl rounded-2xl bg-white/10 px-6 py-2 text-center text-base font-semibold">Connexion au serveur interrompue… nouvelle tentative en cours.</div>

    <h1 class="text-center text-3xl font-extrabold tracking-tight sm:text-4xl print:text-4xl">{{ $title }}</h1>

    <div x-show="!url" x-cloak class="max-w-3xl rounded-2xl bg-white/10 p-8 text-center text-2xl font-bold print:border print:border-black print:bg-white">
        Aucun réseau détecté.<br><span class="text-lg font-semibold">Connectez le PC au Wi-Fi ou au câble de la salle : cette page se met à jour toute seule.</span>
    </div>

    <div x-show="url" class="flex w-full max-w-7xl flex-col items-center gap-8 lg:flex-row lg:justify-center print:flex-col">
        {{-- @container : la taille de l'adresse suit la largeur de SA colonne (à côté du QR), pour tenir sur une ligne sans être coupée au milieu --}}
        <div class="@container flex w-full min-w-0 flex-col items-center gap-4 text-center lg:flex-1">
            <div class="text-lg font-semibold uppercase tracking-widest text-[#c9d6ee] print:text-gray-600">Pour participer, ouvrez dans votre navigateur :</div>
            <div class="whitespace-nowrap font-extrabold leading-none tracking-tight text-[clamp(1.4rem,8cqi,6rem)]" x-text="host">{{ preg_replace('#^https?://#', '', (string) $state['url']) }}</div>
            @if (! empty($state['names']))
                <div class="max-w-3xl text-lg font-semibold text-[#c9d6ee] print:text-[13pt] print:text-gray-700">Ou, sur iPhone, Mac et PC : @foreach ($state['names'] as $n)<strong class="whitespace-nowrap text-white print:text-black">{{ preg_replace('#^https?://#', '', $n) }}</strong>@unless ($loop->last) · @endunless @endforeach</div>
            @endif
            <div x-show="wifi" x-cloak class="mt-2 rounded-full bg-white/10 px-6 py-3 text-2xl font-bold print:border print:border-black print:bg-white">
                📶 Réseau Wi-Fi : <span x-text="wifi">{{ $state['wifi'] }}</span>
            </div>
        </div>
        <div class="rounded-3xl bg-white p-5 shadow-2xl [&>svg]:h-auto [&>svg]:w-[min(70vw,340px)] print:shadow-none print:[&>svg]:w-[80mm]" x-html="qr" role="img" aria-label="QR code de l'adresse">{!! $state['qr'] !!}</div>
    </div>

    <ol class="w-full max-w-4xl list-decimal space-y-2 rounded-2xl bg-white/10 px-10 py-6 text-xl font-semibold leading-snug print:border print:border-black print:bg-white print:text-[15pt]">
        <li>Connectez votre téléphone ou votre PC au Wi-Fi <strong x-show="wifi" x-text="wifi"></strong><span x-show="!wifi">de la salle</span>.</li>
        <li>Scannez le QR code, ou tapez l'adresse ci-dessus dans votre navigateur.</li>
        <li>Évaluation : saisissez le <strong>code personnel</strong> remis par le formateur. Pour réviser : touchez « Commencer l'entraînement ».</li>
    </ol>

    <div x-show="candidates.length > 1" x-cloak class="max-w-4xl text-center text-sm text-[#c9d6ee] print:hidden">
        Autres adresses du PC :
        <template x-for="c in candidates.filter(c => !c.selected)" :key="c.address"><span class="mx-2 font-mono" x-text="c.address + ' (' + c.label + ')'"></span></template>
        — choisissez l'adresse à afficher dans <em>Espace formateur › Réglages</em>.
    </div>

    <div class="flex items-center gap-4 text-sm text-[#c9d6ee] print:hidden">
        <span>Vérifié à <span x-text="checked_at"></span></span>
        <button type="button" onclick="window.print()" class="btn min-h-11 rounded-[10px] border-[1.5px] border-white/50 text-sm text-white">Imprimer la fiche A4</button>
    </div>
</main>
@endsection