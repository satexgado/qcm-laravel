<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class SettingsController extends Controller
{
    public function edit()
    {
        return view('admin.settings', [
            'threshold' => Setting::get('threshold'), 'duration' => Setting::get('duration_min'), 'questionsCount' => Setting::questionsCount(), 'activeCount' => \App\Models\Question::where('is_active', true)->count(), 'title' => Setting::get('title'),
            'hasCode' => (bool) Setting::get('access_code'), 'logo' => Setting::get('logo_path'),
        ]);
    }

    public function update(Request $request)
    {
        $d = $request->validate([
            'threshold' => ['required', 'integer', 'between:0,100'],
            'duration_min' => ['required', 'integer', 'between:1,300'],
            'questions_count' => ['required', 'integer', 'min:1', 'max:'.max(1, min(200, \App\Models\Question::where('is_active', true)->count()))],
            'title' => ['required', 'string', 'max:120'],
            'access_code' => ['nullable', 'string', 'min:4', 'max:100'],
        ], [
            'threshold.*' => 'Le seuil doit être un entier compris entre 0 et 100 %.',
            'duration_min.*' => 'La durée doit être un nombre entier de minutes entre 1 et 300.',
            'questions_count.*' => 'Le nombre de questions doit être un entier entre 1 et le nombre de questions actives de la banque.',
            'access_code.min' => "Le code d'accès doit contenir au moins 4 caractères.",
        ]);

        Setting::set('threshold', $d['threshold']);
        Setting::set('duration_min', $d['duration_min']);
        Setting::set('questions_count', $d['questions_count']);
        Setting::set('title', trim($d['title']));
        if (! empty($d['access_code'])) {
            Setting::set('access_code', Hash::make(mb_strtolower(trim($d['access_code']))));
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
