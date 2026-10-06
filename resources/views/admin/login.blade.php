@extends('layouts.app')

@section('body')
<main class="flex flex-1 items-center justify-center px-4 py-8">
    <form method="POST" action="{{ route('admin.login.submit') }}" class="card flex w-full max-w-[460px] flex-col gap-4 p-7">
        @csrf
        <h1 class="text-2xl font-extrabold text-navy">Espace formateur</h1>
        <div class="flex flex-col gap-1.5">
            <label for="f-email" class="label">Adresse e-mail</label>
            <input id="f-email" name="email" type="email" autocomplete="username" required value="{{ old('email') }}" class="input">
            @error('email')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <div class="flex flex-col gap-1.5">
            <label for="f-pwd" class="label">Mot de passe</label>
            <input id="f-pwd" name="password" type="password" autocomplete="current-password" required class="input">
            @error('password')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        </div>
        <button type="submit" class="btn-primary min-h-[54px] text-[17px]">Se connecter</button>
        <a href="{{ route('home') }}" class="min-h-11 text-center text-[15px] text-muted underline">Retour à l'accueil</a>
    </form>
</main>
@endsection
