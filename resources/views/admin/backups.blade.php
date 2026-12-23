@extends('layouts.admin')

@section('content')
@php
    $minutes = $lastOk ? (int) $lastOk->diffInMinutes(now(), true) : null;
    $stale = $minutes === null || $minutes > 30;
    $reasons = ['auto' => 'Automatique', 'manuelle' => 'Manuelle', 'demarrage' => 'Au démarrage', 'arret' => "À l'arrêt", 'avant-restauration' => 'Avant une restauration', 'avant-purge' => 'Avant une purge', 'avant-suppression-sondage' => 'Avant suppression d’un sondage', 'avant-suppression-banque' => 'Avant suppression de questions', 'avant-import-banque' => 'Avant un import', 'importee' => 'Importée'];
@endphp

<div class="panel flex flex-wrap items-center gap-4 !p-5 {{ $lastError ? 'border-bad bg-bad-soft' : ($stale ? 'border-warn bg-warn-soft' : '') }}">
    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <h2 class="text-lg font-extrabold text-navy">État des sauvegardes</h2>
        @if ($lastError)
            <p role="alert" class="text-sm font-semibold text-bad-ink">Dernière tentative en échec : {{ $lastError }}</p>
        @endif
        <p class="text-sm {{ $stale ? 'font-bold text-warn-ink' : 'text-muted' }}">
            @if ($lastOk)
                Dernière sauvegarde réussie : {{ $lastOk->format('d/m/Y à H:i') }} (il y a {{ $minutes }} min).
                @if ($stale) Cela fait longtemps : le script de lancement est-il bien en cours d'exécution ? @endif
            @else
                Aucune sauvegarde pour l'instant.
            @endif
        </p>
        <p class="text-[13px] leading-snug text-muted">Une sauvegarde automatique est faite toutes les 10 minutes (si quelque chose a changé), au démarrage et à l'arrêt. Elle est cohérente même pendant que les participants répondent.</p>
    </div>
    <form method="POST" action="{{ route('admin.backups.create') }}">@csrf
        <button class="btn-primary min-h-[48px]">Sauvegarder maintenant</button>
    </form>
</div>

<div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,420px),1fr))] items-start gap-4">
    <form method="POST" action="{{ route('admin.backups.settings') }}" class="panel flex flex-col gap-3 !p-5">@csrf
        <h2 class="text-lg font-extrabold text-navy">Copie sur un second dossier (recommandé)</h2>
        <p class="text-[13px] leading-snug text-muted">Chaque sauvegarde est aussi copiée ici (clé USB, disque externe, dossier OneDrive…). Protège d'une panne ou d'un vol du PC.</p>
        <input name="extra_dir" value="{{ old('extra_dir', $extraDir) }}" placeholder="Ex. E:\Sauvegardes-QCM" class="input-sm font-mono">
        @if ($extraError)<div role="alert" class="field-err">{{ $extraError }}</div>@elseif ($extraDir && $extraOk)<div class="text-[13px] font-semibold text-ok-ink">Dernière copie réussie : {{ $extraOk->format('d/m/Y H:i') }}</div>@endif
        <button class="btn-outline min-h-[44px]">Enregistrer et tester</button>
    </form>

    <form method="POST" action="{{ route('admin.backups.upload') }}" enctype="multipart/form-data" class="panel flex flex-col gap-3 !p-5">@csrf
        <h2 class="text-lg font-extrabold text-navy">Importer une sauvegarde</h2>
        <p class="text-[13px] leading-snug text-muted">Pour reprendre les données d'un autre PC. Le fichier est vérifié (empreinte, intégrité) avant d'être rangé ; il n'est pas appliqué tant que vous ne cliquez pas sur « Restaurer ».</p>
        <input type="file" name="file" accept=".zip" required class="text-[15px]">
        <label class="text-[13px] font-bold text-[#334155]">Mot de passe de la sauvegarde (seulement si elle est chiffrée avec un autre mot de passe)
            <input type="password" name="password" autocomplete="off" class="input-sm mt-1">
        </label>
        @error('file')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        <button class="btn-outline min-h-[44px]">Importer</button>
    </form>
</div>

<div class="panel flex flex-col gap-3 !p-5">
    <h2 class="text-lg font-extrabold text-navy">Protéger les sauvegardes par un mot de passe</h2>
    <p class="text-[13px] leading-snug text-muted">Les sauvegardes contiennent les noms, les résultats et les comptes formateurs. Avec un mot de passe, la base est chiffrée (AES-256) dans chaque nouvelle archive, y compris la copie sur clé USB ou OneDrive. Les archives déjà créées restent en clair. <strong>Mot de passe oublié = sauvegardes illisibles sur un autre PC.</strong></p>
    <p class="text-[14px] font-bold {{ $encrypted ? 'text-ok-ink' : 'text-warn-ink' }}">{{ $encrypted ? '🔒 Chiffrement activé' : 'Chiffrement désactivé' }}</p>
    <form method="POST" action="{{ route('admin.backups.password') }}" class="flex flex-wrap items-end gap-3">@csrf
        <label class="flex-[1_1_220px] text-[13px] font-bold text-[#334155]">{{ $encrypted ? 'Nouveau mot de passe' : 'Mot de passe' }}
            <input type="password" name="password" minlength="8" maxlength="100" required autocomplete="new-password" class="input-sm mt-1">
        </label>
        <label class="flex-[1_1_220px] text-[13px] font-bold text-[#334155]">Confirmation
            <input type="password" name="password_confirmation" minlength="8" maxlength="100" required autocomplete="new-password" class="input-sm mt-1">
        </label>
        <button class="btn-outline min-h-[46px]">{{ $encrypted ? 'Changer' : 'Activer' }}</button>
    </form>
    @error('password')<div role="alert" class="field-err">{{ $message }}</div>@enderror
    @if ($encrypted)
        <form method="POST" action="{{ route('admin.backups.password') }}" onsubmit="return confirm('Les prochaines sauvegardes seront en clair. Continuer ?')">@csrf
            <input type="hidden" name="disable" value="1">
            <button class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-muted">Désactiver le chiffrement</button>
        </form>
    @endif
</div>

<div class="overflow-x-auto rounded-[14px] border border-line bg-white">
    <table class="w-full min-w-[760px] border-collapse text-sm">
        <thead><tr class="bg-[#f3f6fb] text-left text-[13px] font-extrabold text-navy">
            <th class="px-3 py-3">Date</th><th class="px-3 py-3">Type</th><th class="px-3 py-3">Contenu</th><th class="px-3 py-3">Taille</th><th class="px-3 py-3">Actions</th>
        </tr></thead>
        <tbody>
        @forelse ($backups as $b)
            <tr class="border-b border-[#eef1f6] align-top">
                <td class="whitespace-nowrap px-3 py-2.5 font-bold">{{ date('d/m/Y H:i:s', $b['at']) }}</td>
                <td class="px-3 py-2.5"><span class="chip">{{ $reasons[$b['reason']] ?? $b['reason'] }}</span>@if ($b['encrypted']) <span title="Chiffrée" aria-label="Chiffrée">🔒</span>@endif</td>
                <td class="px-3 py-2.5 text-muted">
                    @if ($b['counts'])
                        {{ $b['counts']['attempts'] }} tentative(s) · {{ $b['counts']['attempt_answers'] }} réponse(s) · {{ $b['counts']['invitations'] }} convocation(s)
                    @else <span class="font-bold text-bad-ink">fichier illisible</span> @endif
                </td>
                <td class="whitespace-nowrap px-3 py-2.5">{{ number_format($b['bytes'] / 1024, 0, ',', ' ') }} Ko</td>
                <td class="px-3 py-2">
                    <div class="flex flex-wrap items-center gap-1.5" x-data="{ open: false }">
                        <a href="{{ route('admin.backups.download', $b['name']) }}" class="btn btn-sm border-[1.5px] border-brand bg-white text-brand no-underline">Télécharger</a>
                        @if ($b['valid'])
                            <button type="button" @click="open = !open" class="btn btn-sm border-[1.5px] border-bad bg-white text-bad">Restaurer…</button>
                        @endif
                        <form method="POST" action="{{ route('admin.backups.destroy', $b['name']) }}" onsubmit="return confirm('Supprimer cette sauvegarde ?')">@csrf @method('DELETE')
                            <button class="btn btn-sm border-[1.5px] border-[#c5cfdf] bg-white text-muted">Supprimer</button>
                        </form>
                        <form x-show="open" x-cloak method="POST" action="{{ route('admin.backups.restore', $b['name']) }}" class="mt-2 flex w-full flex-wrap items-center gap-2 rounded-[10px] border border-bad bg-bad-soft p-3">@csrf
                            <span class="w-full text-[13px] font-semibold text-bad-ink">Remplace TOUTES les données actuelles par celles de cette sauvegarde. L'état actuel est sauvegardé juste avant. Les participants sont mis en pause quelques secondes. Tapez RESTAURER pour confirmer :</span>
                            <input name="confirm" autocomplete="off" required placeholder="RESTAURER" class="input-sm !h-10 !w-40 font-mono">
                            @if ($b['encrypted'])
                                <input type="password" name="password" autocomplete="off" aria-label="Mot de passe de la sauvegarde" placeholder="Mot de passe (si différent)" class="input-sm !h-10 !w-56">
                            @endif
                            <button class="btn-bad btn-sm">Restaurer maintenant</button>
                        </form>
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="px-4 py-8 text-center text-[15px] text-muted">Aucune sauvegarde. Cliquez sur « Sauvegarder maintenant ».</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<p class="text-[13px] text-muted">Conservation : les 24 plus récentes, une par heure pendant 48 h, une par jour pendant 30 jours ; les sauvegardes « manuelles » (20 dernières) et « avant restauration » (10 dernières) sont toujours gardées.</p>

<div id="purge" class="panel flex flex-col gap-3 !p-5">
    <h2 class="text-lg font-extrabold text-navy">Effacer les anciennes données</h2>
    <p class="text-[13px] leading-snug text-muted">Pour ne pas garder indéfiniment des noms et des résultats. Concerne les candidats sans activité depuis la période choisie, les entraînements anonymes terminés et les réponses des sondages fermés. La banque de questions, les comptes et les réglages ne sont pas touchés. Les sauvegardes déjà faites contiennent encore ces données jusqu'à leur suppression.</p>
    <form method="GET" action="{{ route('admin.backups') }}#purge" class="flex flex-wrap items-end gap-3">
        <label class="text-[13px] font-bold text-[#334155]">Données de plus de
            <select name="purge" class="input-sm mt-1 !w-48">
                @foreach (\App\Services\DataPurge::PERIODS as $m)
                    <option value="{{ $m }}" @selected(($purgeMonths ?? 12) === $m)>{{ $m }} mois</option>
                @endforeach
            </select>
        </label>
        <button class="btn-outline min-h-[46px]">Voir ce qui serait effacé</button>
    </form>
    @if ($purgeCounts)
        @if (array_sum($purgeCounts) === 0)
            <p class="text-[14px] font-bold text-ok-ink">Rien à effacer pour plus de {{ $purgeMonths }} mois.</p>
        @else
            <form method="POST" action="{{ route('admin.backups.purge') }}" class="flex flex-col gap-3 rounded-[10px] border border-bad bg-bad-soft p-4">@csrf
                <input type="hidden" name="months" value="{{ $purgeMonths }}">
                <ul class="list-disc pl-5 text-[14px] font-semibold text-bad-ink">
                    <li>{{ $purgeCounts['participants'] }} candidat(s), avec {{ $purgeCounts['attempts'] }} tentative(s) et {{ $purgeCounts['invitations'] }} convocation(s)</li>
                    <li>{{ $purgeCounts['anonymous'] }} entraînement(s) anonyme(s)</li>
                    <li>{{ $purgeCounts['respondents'] }} participation(s) à des sondages fermés, avec leurs réponses</li>
                </ul>
                <p class="text-[13px] text-bad-ink">Une sauvegarde est créée juste avant. Tapez PURGER pour confirmer :</p>
                <div class="flex flex-wrap gap-2">
                    <input name="confirm" autocomplete="off" required placeholder="PURGER" class="input-sm !h-10 !w-40 font-mono">
                    <button class="btn-bad btn-sm">Effacer définitivement</button>
                </div>
            </form>
        @endif
    @endif
</div>
@endsection