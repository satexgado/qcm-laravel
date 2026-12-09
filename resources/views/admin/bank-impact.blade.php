@extends('layouts.admin')

{{-- Page de secours (sans JavaScript) : en temps normal l'aperçu s'affiche en modale sur la banque. --}}
@section('no-refresh', '1')
@section('content')
<div class="mx-auto flex w-full max-w-[640px] flex-col gap-4">
    <div class="panel !p-5">
        @include('admin._bank-impact-form', ['modal' => false])
    </div>
</div>
@endsection
