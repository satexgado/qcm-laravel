@extends('layouts.admin')

@section('content')
@php $pw = $errors->getBag('password'); @endphp
<div class="mx-auto flex w-full max-w-[980px] flex-col gap-4">
    @if (session('status'))<div role="status" class="rounded-[10px] bg-brand-soft px-4 py-3 text-sm font-semibold text-navy">{{ session('status') }}</div>@endif

    <div class="panel flex flex-col gap-3 !p-5">
        <h2 class="text-lg font-extrabold text-navy">Comptes formateurs ({{ $users->count() }})</h2>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[640px] border-collapse text-sm">
                <thead><tr class="bg-[#f3f6fb] text-left text-[13px] font-extrabold text-navy"><th class="px-3 py-2.5">Nom</th><th class="px-3 py-2.5">E-mail</th><th class="px-3 py-2.5">Créé le</th><th class="px-3 py-2.5">Dernière connexion</th><th class="px-3 py-2.5">Actions</th></tr></thead>
                <tbody>
                @foreach ($users as $u)
                    <tr class="border-b border-[#eef1f6] align-top">
                        <td class="px-3 py-2.5 font-bold">{{ $u->name }} @if ($u->id === $me)<span class="chip">Vous</span>@endif</td>
                        <td class="px-3 py-2.5">{{ $u->email }}</td>
                        <td class="whitespace-nowrap px-3 py-2.5">{{ $u->created_at?->format('d/m/Y') }}</td>
                        <td class="whitespace-nowrap px-3 py-2.5">{{ $u->last_login_at ? $u->last_login_at->format('d/m/Y H:i') : '—' }}</td>
                        <td class="px-3 py-2">
                            @if ($u->id !== $me)
                                <div class="flex flex-wrap items-start gap-1.5">
                                    <details class="rounded-lg border border-line">
                                        <summary class="cursor-pointer select-none px-2.5 py-1.5 text-[13px] font-bold text-brand">Réinitialiser le mot de passe</summary>
                                        <form method="POST" action="{{ route('admin.accounts.reset', $u) }}" class="flex flex-col gap-2 border-t border-line p-3">@csrf
                                            <input type="password" name="password" placeholder="Nouveau mot de passe (12 caractères min.)" autocomplete="new-password" required minlength="12" class="input-sm">
                                            <input type="password" name="password_confirmation" placeholder="Confirmer" autocomplete="new-password" required class="input-sm">
                                            <button class="btn btn-sm bg-brand text-white">Enregistrer</button>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('admin.accounts.destroy', $u) }}" onsubmit="return confirm('Supprimer le compte {{ $u->email }} ?')">@csrf @method('DELETE')
                                        <button class="btn btn-sm border-[1.5px] border-bad bg-white text-bad">Supprimer</button>
                                    </form>
                                </div>
                            @else
                                <span class="text-[13px] text-muted">—</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        @if ($errors->any() && ! $pw->any())<ul class="list-disc pl-5 text-sm font-semibold text-bad">@foreach ($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>@endif
    </div>

    <div class="grid grid-cols-[repeat(auto-fit,minmax(min(100%,420px),1fr))] items-start gap-4">
        <form method="POST" action="{{ route('admin.accounts.store') }}" class="panel flex flex-col gap-3 !p-5">@csrf
            <h2 class="text-lg font-extrabold text-navy">Ajouter un formateur</h2>
            <div class="flex flex-col gap-1.5"><label for="a-name" class="label">Nom</label><input id="a-name" name="name" value="{{ old('name') }}" maxlength="80" required class="input-sm"></div>
            <div class="flex flex-col gap-1.5"><label for="a-email" class="label">Adresse e-mail (identifiant)</label><input id="a-email" type="email" name="email" value="{{ old('email') }}" maxlength="120" required class="input-sm"></div>
            <div class="flex flex-col gap-1.5"><label for="a-pass" class="label">Mot de passe initial <span class="font-normal text-muted">(12 caractères minimum)</span></label><input id="a-pass" type="password" name="password" autocomplete="new-password" required minlength="12" class="input-sm"></div>
            <div class="flex flex-col gap-1.5"><label for="a-pass2" class="label">Confirmer le mot de passe</label><input id="a-pass2" type="password" name="password_confirmation" autocomplete="new-password" required class="input-sm"></div>
            <button class="btn-primary min-h-[46px]">Créer le compte</button>
        </form>

        <form method="POST" action="{{ route('admin.accounts.password') }}" class="panel flex flex-col gap-3 !p-5">@csrf
            <h2 class="text-lg font-extrabold text-navy">Changer mon mot de passe</h2>
            <div class="flex flex-col gap-1.5"><label for="p-cur" class="label">Mot de passe actuel</label><input id="p-cur" type="password" name="current_password" autocomplete="current-password" required class="input-sm"></div>
            <div class="flex flex-col gap-1.5"><label for="p-new" class="label">Nouveau mot de passe <span class="font-normal text-muted">(12 caractères minimum)</span></label><input id="p-new" type="password" name="password" autocomplete="new-password" required minlength="12" class="input-sm"></div>
            <div class="flex flex-col gap-1.5"><label for="p-new2" class="label">Confirmer le nouveau mot de passe</label><input id="p-new2" type="password" name="password_confirmation" autocomplete="new-password" required class="input-sm"></div>
            @if ($pw->any())<ul role="alert" class="list-disc pl-5 text-sm font-semibold text-bad">@foreach ($pw->all() as $e)<li>{{ $e }}</li>@endforeach</ul>@endif
            <button class="btn-primary min-h-[46px]">Changer mon mot de passe</button>
            <p class="text-[13px] leading-snug text-muted">Les autres sessions ouvertes avec ce compte sont fermées. <strong>Mot de passe oublié ?</strong> Sur le PC serveur : <code>php artisan qcm:make-admin votre@email</code> (voir le guide).</p>
        </form>
    </div>
</div>
@endsection
