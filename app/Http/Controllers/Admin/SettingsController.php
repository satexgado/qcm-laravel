<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TestType;
use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SettingsController extends Controller
{
    public function __construct(private \App\Services\NetworkInfo $net)
    {
    }

    public function edit()
    {
        return view('admin.settings', [
            'types' => TestType::cases(), 'activeCount' => Question::where('is_active', true)->count(), 'title' => Setting::get('title'),
            'logo' => Setting::get('logo_path'), 'signerName' => Setting::get('certificate.signer_name', ''), 'signerTitle' => Setting::get('certificate.signer_title', ''), 'grace' => Setting::graceSeconds(), 'adminLocalOnly' => Setting::adminLocalOnly(), 'adminIdle' => Setting::adminIdleMinutes(), 'trackLeaves' => Setting::trackLeaves(), 'reopenWindow' => Setting::reopenWindowMinutes(), 'mdnsOn' => Setting::mdnsEnabled(), 'mdnsName' => Setting::mdnsName(), 'hostName' => strtolower((string) gethostname()), 'leaveMin' => Setting::leaveMinSeconds(), 'isLocal' => $this->net->isLocalRequest(request()->server('REMOTE_ADDR')), 'candidates' => $this->net->candidates(), 'roomIp' => Setting::get('room.selected_ip'), 'roomWifi' => Setting::get('room.wifi_name', ''), 'detectedWifi' => \App\Services\NetworkInfo::windowsSsid(),
        ]);
    }

    public function update(Request $request)
    {
        $maxQuestions = max(1, min(200, Question::where('is_active', true)->count()));

        $rules = ['title' => ['required', 'string', 'max:120'], 'grace_seconds' => ['sometimes', 'integer', 'between:0,600'], 'admin_local_only' => ['sometimes', 'boolean'], 'admin_idle_minutes' => ['sometimes', 'integer', 'between:1,240'], 'track_leaves' => ['sometimes', 'boolean'], 'room_mdns' => ['sometimes', 'boolean'], 'room_mdns_name' => ['sometimes', 'string', 'regex:/^[a-z0-9-]{1,30}$/'], 'reopen_window_minutes' => ['sometimes', 'integer', 'between:0,240'], 'leave_min_seconds' => ['sometimes', 'integer', 'between:0,120'], 'room_ip' => ['sometimes', 'nullable', 'string', 'max:45'], 'room_wifi' => ['sometimes', 'nullable', 'string', 'max:60'], 'signer_name' => ['sometimes', 'nullable', 'string', 'max:60'], 'signer_title' => ['sometimes', 'nullable', 'string', 'max:80']];
        $request->merge(['admin_local_only' => $request->has('admin_local_only') ? filter_var($request->input('admin_local_only'), FILTER_VALIDATE_BOOLEAN) : null]);
        if ($request->input('admin_local_only') === null) {
            $request->request->remove('admin_local_only');
        }
        $messages = ['room_mdns_name.regex' => 'Le nom ne peut contenir que des lettres minuscules, des chiffres et des tirets (30 caractères au plus).', 'grace_seconds.*' => 'Le délai de grâce doit être un nombre entier de secondes entre 0 et 600.'];
        foreach (TestType::cases() as $t) {
            $k = "types.{$t->value}";
            $rules["$k.questions"] = ['required', 'integer', 'min:1', "max:{$maxQuestions}"];
            $rules["$k.duration"] = ['required', 'integer', 'between:1,300'];
            $rules["$k.threshold"] = ['required', 'integer', 'between:0,100'];
            $rules["$k.review"] = ['sometimes', 'in:'.implode(',', array_keys(TestType::REVIEW_LABELS))];
            $messages["$k.questions.*"] = "{$t->label()} : le nombre de questions doit être un entier entre 1 et {$maxQuestions} (questions actives de la banque).";
            $messages["$k.duration.*"] = "{$t->label()} : la durée doit être un nombre entier de minutes entre 1 et 300.";
            $messages["$k.threshold.*"] = "{$t->label()} : le seuil doit être un entier compris entre 0 et 100 %.";
        }
        $d = $request->validate($rules, $messages);
        if (! empty($d['room_ip']) && ! in_array($d['room_ip'], array_column($this->net->candidates(), 'address'), true)) {
            return back()->withInput()->withErrors(['room_ip' => "Cette adresse n'est plus disponible sur le PC : choisissez-en une dans la liste."]);
        }

        foreach (TestType::cases() as $t) {
            foreach (['questions', 'duration', 'threshold'] as $p) {
                Setting::set($t->settingKey($p), $d['types'][$t->value][$p]);
            }
            if (isset($d['types'][$t->value]['review'])) {
                Setting::set($t->settingKey('review'), $d['types'][$t->value]['review']);
            }
        }
        Setting::set('title', trim($d['title']));
        // La protection ne se désactive que DEPUIS le PC serveur (un appareil distant pourrait l'enlever pour s'ouvrir la porte).
        if (array_key_exists('admin_local_only', $d)) {
            if (! $d['admin_local_only'] && Setting::adminLocalOnly() && ! $this->net->isLocalRequest($request->server('REMOTE_ADDR'))) {
                return back()->withInput()->withErrors(['admin_local_only' => 'Cette protection ne peut être désactivée que depuis le PC serveur lui-même.']);
            }
            Setting::set('admin.local_only', $d['admin_local_only'] ? '1' : '0');
        }
        if (array_key_exists('track_leaves', $d)) {
            Setting::set('track_leaves', $d['track_leaves'] ? '1' : '0');
        }
        if (array_key_exists('room_mdns', $d)) {
            Setting::set('room.mdns', $d['room_mdns'] ? '1' : '0');
        }
        if (isset($d['room_mdns_name'])) {
            Setting::set('room.mdns_name', $d['room_mdns_name']);
        }
        if (isset($d['reopen_window_minutes'])) {
            Setting::set('reopen_window_minutes', $d['reopen_window_minutes']);
        }
        if (isset($d['leave_min_seconds'])) {
            Setting::set('leave_min_seconds', $d['leave_min_seconds']);
        }
        if (isset($d['admin_idle_minutes'])) {
            Setting::set('admin.idle_minutes', $d['admin_idle_minutes']);
        }
        if (array_key_exists('room_ip', $d)) {
            Setting::set('room.selected_ip', $d['room_ip'] ?: null);
        }
        if (array_key_exists('room_wifi', $d)) {
            Setting::set('room.wifi_name', trim((string) $d['room_wifi']) ?: null);
        }
        foreach (['signer_name', 'signer_title'] as $k) {
            if (array_key_exists($k, $d)) {
                Setting::set('certificate.'.$k, trim((string) $d[$k]) ?: null);
            }
        }
        if (isset($d['grace_seconds'])) {
            Setting::set('grace_seconds', $d['grace_seconds']);
        }

        return back()->with('status', 'Réglages enregistrés.');
    }

    public function logo(Request $request)
    {
        $request->validate(['logo' => ['required', 'file', 'mimes:png,jpg,jpeg', 'max:2048']], [
            'logo.*' => 'Importez une image PNG ou JPG de 2 Mo maximum.',
        ]);

        $img = @imagecreatefromstring(file_get_contents($request->file('logo')->getRealPath()));
        if (! $img) {
            return back()->withErrors(['logo' => "Image illisible."]);
        }

        // Réduction à 600×300 max, enregistrée en PNG (transparence conservée).
        [$w, $h] = [imagesx($img), imagesy($img)];
        $r = min(1, 600 / $w, 300 / $h);
        $out = imagecreatetruecolor((int) round($w * $r), (int) round($h * $r));
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $img, 0, 0, 0, 0, imagesx($out), imagesy($out), $w, $h);

        ob_start();
        imagepng($out);
        $png = ob_get_clean();

        $old = Setting::get('logo_path');
        $path = 'logos/logo-'.time().'.png';
        Storage::disk('public')->put($path, $png);
        Setting::set('logo_path', $path);
        if ($old) {
            Storage::disk('public')->delete($old);
        }

        return back()->with('status', 'Logo enregistré.');
    }

    public function removeLogo()
    {
        if ($old = Setting::get('logo_path')) {
            Storage::disk('public')->delete($old);
        }
        Setting::set('logo_path', null);

        return back()->with('status', 'Logo retiré.');
    }
}