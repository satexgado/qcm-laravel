<?php

namespace App\Services;

use App\Models\Attempt;
use App\Models\Setting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Attestation de réussite à remettre au candidat : ni note, ni réponses, ni aucune information de suivi. */
class CertificatePdf
{
    public function download(Attempt $attempt)
    {
        $pdf = Pdf::loadView('pdf.certificate', $this->data($attempt))
            ->setPaper('a4', 'landscape')->setOption(['enable_font_subsetting' => true]);
        $safe = fn (string $s) => trim(preg_replace('/[^A-Z0-9]+/', '_', NameNormalizer::norm(Str::ascii($s))), '_');

        return $pdf->download('Attestation_'.$safe($attempt->participant->nom).'_'.$safe($attempt->participant->prenom).'.pdf');
    }

    /** Seules ces valeurs atteignent le document. */
    public function data(Attempt $attempt): array
    {
        $path = Setting::get('logo_path');

        return [
            'name' => $attempt->participant->fullName(),
            'test' => mb_strtolower($attempt->typeLabel()),
            'date' => ($attempt->ended_at ?? $attempt->started_at)->locale('fr')->isoFormat('D MMMM YYYY'),
            'title' => Setting::get('title'),
            'logo' => $path && Storage::disk('public')->exists($path) ? 'data:image/png;base64,'.base64_encode(Storage::disk('public')->get($path)) : null,
            'signerName' => Setting::get('certificate.signer_name'),
            'signerTitle' => Setting::get('certificate.signer_title'),
        ];
    }
}
