@extends('layouts.admin')

@section('content')
<div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,380px),1fr))] items-start gap-4">
    <form method="POST" action="{{ route('admin.settings.update') }}" class="panel flex flex-col gap-4 !p-5">
        @csrf
        <h2 class="text-lg font-extrabold text-navy">Paramètres du QCM</h2>
        <div class="flex flex-col gap-1.5">
            <label for="s-title" class="label">Titre</label>
            <input id="s-title" name="title" maxlength="120" required value="{{ old('title', $title) }}" class="input">
            @error('title')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <p class="text-[13px] leading-normal text-muted">Chaque type de test a ses propres paramètres. {{ $activeCount }} question(s) active(s) dans la banque (maximum possible par test).</p>
        @foreach ($types as $t)
            <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
                <legend class="px-1.5 text-base font-extrabold text-navy">{{ $t->label() }}</legend>
                <div class="grid grid-cols-3 gap-3">
                    @foreach ([['questions', 'Questions', 1, max(1, $activeCount), $t->questions()], ['duration', 'Durée (min)', 1, 300, $t->durationMin()], ['threshold', 'Seuil (%)', 0, 100, $t->threshold()]] as [$p, $lab, $min, $max, $val])
                        <div class="flex flex-col gap-1.5">
                            <label for="s-{{ $t->value }}-{{ $p }}" class="text-[13px] font-semibold">{{ $lab }}</label>
                            <input id="s-{{ $t->value }}-{{ $p }}" name="types[{{ $t->value }}][{{ $p }}]" type="number" min="{{ $min }}" max="{{ $max }}" required
                                   value="{{ old("types.{$t->value}.{$p}", $val) }}" class="input-sm">
                            @error("types.{$t->value}.{$p}")<div role="alert" class="field-err">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="s-{{ $t->value }}-review" class="text-[13px] font-semibold">Après le test, le candidat voit</label>
                    <select id="s-{{ $t->value }}-review" name="types[{{ $t->value }}][review]" class="input-sm">
                        @foreach (\App\Enums\TestType::REVIEW_LABELS as $rv => $rl)<option value="{{ $rv }}" @selected(old("types.{$t->value}.review", $t->review()) === $rv)>{{ $rl }}</option>@endforeach
                    </select>
                    <span class="text-[13px] leading-snug text-muted">Vaut pour la page de résultat ET pour le PDF du candidat. Avec la correction complète, les bonnes réponses peuvent être partagées entre candidats de sessions différentes.</span>
                    @error("types.{$t->value}.review")<div role="alert" class="field-err">{{ $message }}</div>@enderror
                </div>
            </fieldset>
        @endforeach        <div class="flex flex-col gap-1.5">
            <label for="s-grace" class="label">Délai de grâce après l'échéance (secondes)</label>
            <input id="s-grace" name="grace_seconds" type="number" min="0" max="600" required value="{{ old('grace_seconds', $grace) }}" class="input-sm">
            <div class="text-[13px] leading-snug text-muted">Un téléphone qui perd le Wi-Fi juste avant la fin peut encore envoyer, pendant ce délai, les réponses données AVANT l'échéance. Aucune nouvelle réponse n'est acceptée après la fin. 0 = strict.</div>
            @error('grace_seconds')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
            <legend class="px-1.5 text-base font-extrabold text-navy">Sécurité de l'espace formateur</legend>
            <label class="flex items-start gap-3 text-[15px] font-semibold">
                <input type="hidden" name="admin_local_only" value="0">
                <input type="checkbox" name="admin_local_only" value="1" @checked(old('admin_local_only', $adminLocalOnly)) class="mt-1 size-5 accent-brand">
                <span>Espace formateur accessible uniquement depuis le PC serveur
                    <span class="block text-[13px] font-normal leading-snug text-muted">Recommandé : les participants, sur le même réseau, ne peuvent alors même pas ouvrir la page de connexion.
                        @if (! $isLocal && $adminLocalOnly) <strong class="text-warn-ink">Vous n'êtes pas sur le PC serveur : vous ne pourriez pas la désactiver.</strong> @endif</span>
                </span>
            </label>
            @error('admin_local_only')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            <div class="flex flex-col gap-1.5">
                <label for="s-idle" class="text-[13px] font-semibold">Déconnexion après inactivité (minutes)</label>
                <input id="s-idle" name="admin_idle_minutes" type="number" min="1" max="240" required value="{{ old('admin_idle_minutes', $adminIdle) }}" class="input-sm">
                @error('admin_idle_minutes')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </div>
        </fieldset>
        <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
            <legend class="px-1.5 text-base font-extrabold text-navy">Réouverture d'un test validé</legend>
            <div class="flex flex-col gap-1.5">
                <label for="s-reopen" class="text-[13px] font-semibold">Un test validé peut être rouvert pendant (minutes après sa validation)</label>
                <input id="s-reopen" name="reopen_window_minutes" type="number" min="0" max="240" required value="{{ old('reopen_window_minutes', $reopenWindow) }}" class="input-sm">
                <span class="text-[13px] text-muted">0 = réouverture désactivée. Utile après un clic « Valider » par erreur ou un incident technique ; l'action est notée dans le journal.</span>
                @error('reopen_window_minutes')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </div>
        </fieldset>
        <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
            <legend class="px-1.5 text-base font-extrabold text-navy">Sorties de la page pendant un test</legend>
            <label class="flex items-start gap-3 text-[15px] font-semibold">
                <input type="hidden" name="track_leaves" value="0">
                <input type="checkbox" name="track_leaves" value="1" @checked(old('track_leaves', $trackLeaves)) class="mt-1 size-5 accent-brand">
                <span>Enregistrer les sorties de la page
                    <span class="block text-[13px] font-normal leading-snug text-muted">Chaque fois qu'un candidat change d'onglet ou d'application, verrouille l'écran ou recharge la page, l'heure et la durée sont notées et visibles dans le détail du résultat. Le candidat en est informé. Un écran qui se verrouille compte aussi comme une sortie : c'est un indice, pas une preuve.</span>
                </span>
            </label>
            <div class="flex flex-col gap-1.5">
                <label for="s-leave" class="text-[13px] font-semibold">Absence significative à partir de (secondes)</label>
                <input id="s-leave" name="leave_min_seconds" type="number" min="0" max="120" required value="{{ old('leave_min_seconds', $leaveMin) }}" class="input-sm">
                <span class="text-[13px] text-muted">Les absences plus courtes sont listées mais ne sont pas comptées dans le total ni dans le badge ⚠.</span>
                @error('leave_min_seconds')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </div>
        </fieldset>
        <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
            <legend class="px-1.5 text-base font-extrabold text-navy">Adresse mémorisable (nom .local)</legend>
            <label class="flex items-start gap-3 text-[15px] font-semibold">
                <input type="hidden" name="room_mdns" value="0">
                <input type="checkbox" name="room_mdns" value="1" @checked(old('room_mdns', $mdnsOn)) class="mt-1 size-5 accent-brand">
                <span>Annoncer un nom court sur le réseau (mDNS)
                    <span class="block text-[13px] font-normal leading-snug text-muted">Les participants peuvent alors saisir <strong>{{ old('room_mdns_name', $mdnsName) }}.local</strong> (suivi du port) au lieu de l'adresse numérique. Fonctionne sur iPhone, Mac, Windows et Linux ; <strong>inégal sur Android</strong> selon la version : le QR code et l'adresse numérique restent la référence. Nécessite d'avoir lancé « Autoriser le pare-feu » une fois, puis de relancer le QCM.</span>
                </span>
            </label>
            <div class="flex flex-col gap-1.5">
                <label for="s-mdns" class="text-[13px] font-semibold">Nom court</label>
                <div class="flex items-center gap-2"><input id="s-mdns" name="room_mdns_name" maxlength="30" pattern="[a-z0-9-]{1,30}" required value="{{ old('room_mdns_name', $mdnsName) }}" class="input-sm !w-[200px]"><span class="text-sm text-muted">.local</span></div>
                <span class="text-[13px] text-muted">Le nom de ce PC (« {{ $hostName }}.local ») est aussi accepté par les appareils compatibles, sans réglage.</span>
                @error('room_mdns_name')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </div>
        </fieldset>
        <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
            <legend class="px-1.5 text-base font-extrabold text-navy">Réseau (page Salle)</legend>
            <div class="flex flex-col gap-1.5">
                <label for="s-roomip" class="text-[13px] font-semibold">Adresse affichée aux participants</label>
                <select id="s-roomip" name="room_ip" class="input-sm">
                    <option value="">Automatique (recommandé)@if ($candidates) — {{ $candidates[0]['address'] }}@endif</option>
                    @foreach ($candidates as $c)
                        <option value="{{ $c['address'] }}" @selected(old('room_ip', $roomIp) === $c['address'])>{{ $c['address'] }} — {{ $c['label'] }}</option>
                    @endforeach
                </select>
                <div class="text-[13px] leading-snug text-muted">Plusieurs adresses (Wi-Fi + câble, VPN…) ? L'automatique choisit la connexion principale du PC. Imposez-en une si les téléphones n'arrivent pas à joindre le serveur.</div>
                @error('room_ip')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="s-roomwifi" class="text-[13px] font-semibold">Nom du Wi-Fi à afficher</label>
                <input id="s-roomwifi" name="room_wifi" maxlength="60" value="{{ old('room_wifi', $roomWifi) }}" placeholder="{{ $detectedWifi ? 'Détecté : '.$detectedWifi : 'Non détecté (PC en câble ?) : saisissez-le' }}" class="input-sm">
            </div>
            <a href="{{ route('room') }}" target="_blank" class="text-sm font-semibold underline">Ouvrir la page Salle (à projeter)</a>
        </fieldset>
        <fieldset class="flex flex-col gap-3 rounded-xl border border-line p-4">
            <legend class="px-1.5 text-base font-extrabold text-navy">Attestation de réussite</legend>
            <p class="text-[13px] leading-snug text-muted">Signataire imprimé sous la ligne de signature. Sans saisie, seule la mention « Signature » apparaît.</p>
            @foreach ([['signer_name', 'Nom du signataire', 60, $signerName], ['signer_title', 'Fonction', 80, $signerTitle]] as [$f, $lab, $max, $val])
                <div class="flex flex-col gap-1.5">
                    <label for="s-{{ $f }}" class="text-[13px] font-semibold">{{ $lab }}</label>
                    <input id="s-{{ $f }}" name="{{ $f }}" maxlength="{{ $max }}" value="{{ old($f, $val) }}" class="input-sm">
                    @error($f)<div role="alert" class="field-err">{{ $message }}</div>@enderror
                </div>
            @endforeach
        </fieldset>
        <p class="text-[13px] leading-normal text-muted">Les nouveaux réglages s'appliquent aux tentatives démarrées après l'enregistrement.</p>
        <button type="submit" class="btn-primary min-h-[52px] text-base">Enregistrer</button>
    </form>

    <div class="panel flex flex-col gap-3.5 !p-5">
        <h2 class="text-lg font-extrabold text-navy">Logo du PDF</h2>
        @if ($logo)
            <div class="flex h-[110px] items-center justify-center rounded-[10px] border border-line bg-white p-2.5">
                <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($logo) }}" alt="Logo actuel" class="max-h-[90px] max-w-full object-contain">
            </div>
        @else
            <div class="flex h-[110px] items-center justify-center rounded-[10px] border-2 border-dashed border-[#c5cfdf] font-mono text-[13px] text-muted">emplacement logo</div>
        @endif
        <form method="POST" action="{{ route('admin.settings.logo') }}" enctype="multipart/form-data" class="flex flex-col gap-2.5">
            @csrf
            <label for="s-logo" class="label">Importer une image (PNG ou JPG)</label>
            <input id="s-logo" name="logo" type="file" accept="image/png,image/jpeg" required class="text-[15px]">
            @error('logo')<div role="alert" class="field-err">{{ $message }}</div>@enderror
            <button class="btn-outline">Enregistrer le logo</button>
        </form>
        @if ($logo)
            <form method="POST" action="{{ route('admin.settings.logo.remove') }}">@csrf @method('DELETE')
                <button class="btn min-h-11 w-full rounded-[10px] border-[1.5px] border-bad bg-white text-sm text-bad">Retirer le logo</button>
            </form>
        @endif
    </div>
</div>
@endsection
