<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\BackupException;
use App\Services\BackupService;
use App\Services\DataPurge;
use Illuminate\Http\Request;

class BackupController extends Controller
{
    public function __construct(private BackupService $backups)
    {
    }

    public function index(Request $request, DataPurge $purge)
    {
        $months = (int) $request->query('purge');
        $months = in_array($months, DataPurge::PERIODS, true) ? $months : null;

        $last = Setting::get('backup.last_ok_at');

        return view('admin.backups', [
            'backups' => $this->backups->list(),
            'lastOk' => $last ? \Illuminate\Support\Carbon::parse($last) : null,
            'lastError' => Setting::get('backup.last_error'),
            'purgeMonths' => $months,
            'purgeCounts' => $months ? $purge->counts($months) : null,
            'encrypted' => $this->backups->hasPassword(),
            'extraDir' => Setting::get('backup.extra_dir', ''),
            'extraError' => Setting::get('backup.extra_error'),
            'extraOk' => ($e = Setting::get('backup.extra_ok_at')) ? \Illuminate\Support\Carbon::parse($e) : null,
        ]);
    }

    public function create()
    {
        try {
            $info = $this->backups->create('manuelle');
        } catch (BackupException $e) {
            return back()->with('status', 'Échec de la sauvegarde : '.$e->getMessage());
        }

        return back()->with('status', 'Sauvegarde créée : '.$info['name']);
    }

    public function download(string $name)
    {
        try {
            $path = $this->backups->path($name);   // refuse tout nom qui n'est pas une sauvegarde du dossier (« ../ » inclus)
        } catch (BackupException) {
            abort(404);
        }

        return response()->download($path, $name, ['Content-Type' => 'application/zip']);
    }

    public function upload(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:512000']], ['file.*' => 'Choisissez un fichier de sauvegarde (.zip, 500 Mo maximum).']);
        try {
            $name = $this->backups->import($request->file('file')->getRealPath(), (string) $request->input('password') ?: null);
        } catch (BackupException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return back()->with('status', "Sauvegarde importée : {$name}. Vous pouvez maintenant la restaurer.");
    }

    public function restore(Request $request, string $name)
    {
        // Double sécurité : action destructive, la confirmation est aussi exigée côté serveur.
        if (strtoupper(trim((string) $request->input('confirm'))) !== 'RESTAURER') {
            return back()->with('status', 'Restauration annulée : tapez RESTAURER pour confirmer.');
        }
        try {
            $r = $this->backups->restore($name, (string) $request->input('password') ?: null);
        } catch (BackupException $e) {
            return back()->with('status', 'Restauration impossible : '.$e->getMessage());
        }

        \App\Services\Audit::log('backup_restored', $name);

        return back()->with('status', 'Restauration terminée ('.$r['counts']['attempts'].' tentative(s), '.$r['counts']['invitations'].' convocation(s)). L\'état précédent est conservé dans '.$r['safety'].'.');
    }

    public function destroy(string $name)
    {
        try {
            $this->backups->delete($name);
        } catch (BackupException $e) {
            return back()->with('status', $e->getMessage());
        }

        return back()->with('status', 'Sauvegarde supprimée.');
    }

    public function purge(Request $request, DataPurge $purge)
    {
        $months = (int) $request->input('months');
        abort_unless(in_array($months, DataPurge::PERIODS, true), 422);
        // Double sécurité : action destructive, la confirmation est aussi exigée côté serveur.
        if (strtoupper(trim((string) $request->input('confirm'))) !== 'PURGER') {
            return redirect()->route('admin.backups')->with('status', 'Effacement annulé : tapez PURGER pour confirmer.');
        }
        try {
            $r = $purge->run($months);
        } catch (BackupException $e) {
            return redirect()->route('admin.backups')->with('status', 'Rien n\'a été effacé : la sauvegarde préalable a échoué. '.$e->getMessage());
        }
        $counts = \Illuminate\Support\Arr::except($r, 'backup');
        \App\Services\Audit::log('data_purged', "plus de {$months} mois", $counts);

        return redirect()->route('admin.backups')->with('status', "Effacé : {$r['participants']} candidat(s) avec {$r['attempts']} tentative(s), {$r['anonymous']} entraînement(s) anonyme(s), {$r['respondents']} participation(s) à des sondages. Sauvegarde préalable : {$r['backup']}.");
    }

    /** Active, change ou désactive le chiffrement des sauvegardes. */
    public function password(Request $request)
    {
        if ($request->boolean('disable')) {
            $this->backups->setPassword(null);
            \App\Services\Audit::log('backup_password', 'désactivé');

            return back()->with('status', 'Chiffrement désactivé : les prochaines sauvegardes seront en clair.');
        }
        $d = $request->validate(['password' => ['required', 'string', 'min:8', 'max:100', 'confirmed']], [
            'password.min' => 'Au moins 8 caractères.', 'password.confirmed' => 'Les deux saisies ne correspondent pas.', 'password.required' => 'Saisissez un mot de passe.',
        ]);
        $this->backups->setPassword($d['password']);
        \App\Services\Audit::log('backup_password', 'activé');
        try {
            $this->backups->create('manuelle');
        } catch (BackupException $e) {
            return back()->with('status', $e->getMessage());
        }

        return back()->with('status', 'Chiffrement activé et sauvegarde chiffrée créée. Notez ce mot de passe : sans lui, les sauvegardes sont inutilisables sur un autre PC.');
    }

    public function settings(Request $request)
    {
        $d = $request->validate(['extra_dir' => ['nullable', 'string', 'max:300']]);
        $dir = trim((string) ($d['extra_dir'] ?? ''));
        Setting::set('backup.extra_dir', $dir === '' ? null : $dir);
        Setting::set('backup.extra_error', null);

        // Essai immédiat : on le sait tout de suite si la clé USB / le dossier n'est pas utilisable.
        if ($dir !== '') {
            try {
                $this->backups->create('manuelle');
            } catch (BackupException $e) {
                return back()->with('status', $e->getMessage());
            }
            $err = Setting::get('backup.extra_error');

            return back()->with('status', $err ? "Dossier enregistré, mais : {$err}" : 'Dossier enregistré : la sauvegarde y a été copiée.');
        }

        return back()->with('status', 'Copie vers un second dossier désactivée.');
    }
}