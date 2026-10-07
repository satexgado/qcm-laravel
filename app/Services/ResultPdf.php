<?php

namespace App\Services;

use App\Models\Attempt;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ResultPdf
{
    public function download(Attempt $attempt)
    {
        $attempt->loadMissing('participant');
        $logoPath = Setting::get('logo_path');
        $logo = null;
        if ($logoPath && Storage::disk('public')->exists($logoPath)) {
            $logo = 'data:image/png;base64,'.base64_encode(Storage::disk('public')->get($logoPath));
        }

        $pdf = Pdf::loadView('pdf.result', [
            'attempt' => $attempt,
            'items' => AttemptReport::items($attempt),
            'title' => Setting::get('title'),
            'logo' => $logo,
        ])->setPaper('a4')->setOption(['enable_font_subsetting' => true]);

        $safe = fn ($s) => trim(preg_replace('/[^A-Z0-9]+/', '_', NameNormalizer::norm($s)), '_');

        $who = $attempt->participant ? $safe($attempt->participant->nom).'_'.$safe(Str::ascii($attempt->participant->prenom)) : 'ANONYME';

        return $pdf->download('Resultat_'.$who.'_'.$attempt->type->value.'_T'.$attempt->number.'.pdf');
    }
}
