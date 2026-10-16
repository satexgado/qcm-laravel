@extends('layouts.admin')

@section('content')
<div class="mx-auto flex w-full max-w-[760px] flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-xl font-extrabold text-navy">Importer des questions (Excel)</h2>
        <a href="{{ route('admin.bank') }}" class="btn min-h-11 border-[1.5px] border-[#c5cfdf] bg-white text-sm text-brand no-underline">← Retour à la banque</a>
    </div>

    <form method="POST" action="{{ route('admin.bank.import.upload') }}" enctype="multipart/form-data" class="panel flex flex-col gap-3.5 !p-5">
        @csrf
        <label for="imp-file" class="text-[15px] font-bold">Fichier Excel (.xlsx)</label>
        <input id="imp-file" type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required
               class="rounded-[10px] border-[1.5px] border-[#7d8ba5] bg-white p-3 text-sm">
        @error('file')<div role="alert" class="field-err">{{ $message }}</div>@enderror
        <p class="text-sm leading-snug text-muted">Rien n'est enregistré à cette étape : vous verrez d'abord un <strong>aperçu</strong> (nouvelles questions, modifications, erreurs) que vous pourrez corriger avant de confirmer. Une sauvegarde automatique est faite au moment de confirmer.</p>
        <button class="btn-primary min-h-[48px]">Analyser le fichier</button>
    </form>

    <div class="panel flex flex-col gap-2 !p-5 text-sm leading-relaxed">
        <h3 class="text-base font-extrabold text-navy">Comment préparer le fichier</h3>
        <ol class="list-decimal pl-5">
            <li><a href="{{ route('admin.bank.export') }}" class="font-bold">Téléchargez la banque actuelle</a> ({{ $total }} questions) : c'est le modèle à modifier.</li>
            <li>Une ligne = une question. Modifiez les cellules, ajoutez des lignes (laissez <em>Code</em> vide pour une nouvelle question).</li>
            <li><em>Bonne(s) réponse(s)</em> : les lettres des bonnes propositions (« B », « A,C »). Pour Vrai / Faux : « Vrai » ou « Faux ».</li>
            <li>Les questions absentes du fichier ne sont <strong>jamais</strong> supprimées.</li>
            <li>Enregistrez en <strong>.xlsx</strong>, puis envoyez le fichier ici.</li>
        </ol>
    </div>
</div>
@endsection
