<?php

namespace App\Services;

use App\Enums\TestType;
use App\Models\Invitation;
use App\Models\Participant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvitationService
{
    /** Sans caractères ambigus (pas de 0/O/1/I/L). 31 symboles × 10 positions ≈ 49 bits. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generateCode(): string
    {
        do {
            $c = '';
            for ($i = 0; $i < 10; $i++) {
                $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $code = substr($c, 0, 5).'-'.substr($c, 5);
        } while (Invitation::where('code', $code)->exists());

        return $code;
    }

    /** Saisie tolérante (casse, espaces, tiret) → forme canonique « XXXXX-XXXXX », ou null si le format est impossible. */
    public static function normalize(?string $input): ?string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $input));

        return strlen($c) === 10 ? substr($c, 0, 5).'-'.substr($c, 5) : null;
    }

    /**
     * Lien personnel (QR code) : l'adresse du PC sur le réseau, pas l'hôte de la requête — l'admin est ouvert
     * depuis « localhost », inutilisable par un téléphone. Null si aucune adresse réseau n'est détectée.
     */
    public static function linkFor(Invitation $invitation, NetworkInfo $net, int $port): ?string
    {
        $address = $net->selected()['address'] ?? null;

        return $address ? NetworkInfo::url($address, $port).'/e/'.$invitation->code : null;
    }

    public function resolve(?string $input): ?Invitation
    {
        $code = self::normalize($input);

        return $code ? Invitation::with(['participant', 'attempt'])->where('code', $code)->first() : null;
    }

    /**
     * Crée une convocation. Refuse si le candidat a déjà une convocation en attente pour ce type
     * (évite d'émettre deux codes pour le même passage).
     */
    public function create(string $nom, string $prenom, TestType $type, ?User $by = null): Invitation
    {
        $participant = Participant::firstOrCreate(['key' => NameNormalizer::key($nom, $prenom)], [
            'nom' => NameNormalizer::norm($nom),
            'prenom' => NameNormalizer::titleCase($prenom),
        ]);

        return $this->createFor($participant, $type, $by);
    }

    public function createFor(Participant $participant, TestType $type, ?User $by = null): Invitation
    {
        abort_if($type->isTraining(), 422, "L'entraînement ne nécessite pas de convocation.");

        $pending = Invitation::with('attempt')->where('participant_id', $participant->id)->where('type', $type->value)
            ->whereNull('revoked_at')->get()->first(fn (Invitation $i) => $i->isPending());
        if ($pending) {
            throw ValidationException::withMessages([
                'nom' => "{$participant->prenom} {$participant->nom} a déjà une convocation en attente pour « {$type->label()} » (code {$pending->code}).",
            ]);
        }

        return Invitation::create([
            'code' => self::generateCode(), 'participant_id' => $participant->id, 'type' => $type->value, 'created_by' => $by?->id,
        ]);
    }

    /**
     * Création par lot : une ligne par candidat, « NOM;Prénom » (séparateurs ; , tabulation) ou « NOM Prénom ».
     *
     * @return array{created: array<int, Invitation>, skipped: array<int, string>}
     */
    public function createBatch(string $lines, TestType $type, ?User $by = null): array
    {
        $created = [];
        $skipped = [];
        foreach (preg_split('/\R/u', $lines) as $n => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s*[;,\t]\s*/u', $line, 2);
            if (count($parts) < 2) {
                $parts = preg_split('/\s+/u', $line, 2);
            }
            if (count($parts) < 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                $skipped[] = "Ligne ".($n + 1)." ignorée (nom et prénom requis) : {$line}";

                continue;
            }
            try {
                $created[] = $this->create(trim($parts[0]), trim($parts[1]), $type, $by);
            } catch (ValidationException $e) {
                $skipped[] = collect($e->errors())->flatten()->first();
            }
        }

        return compact('created', 'skipped');
    }

    /**
     * Corrige le nom / prénom d'un candidat. Convocations et tentatives pointent vers la même fiche : tout suit.
     * Refuse si un AUTRE candidat porte déjà ce nom (pas de fusion automatique).
     */
    public function rename(Participant $participant, string $nom, string $prenom): Participant
    {
        $new = ['nom' => NameNormalizer::norm($nom), 'prenom' => NameNormalizer::titleCase($prenom), 'key' => NameNormalizer::key($nom, $prenom)];
        $old = $participant->fullName();

        DB::transaction(function () use ($participant, $new) {
            $other = Participant::where('key', $new['key'])->where('id', '!=', $participant->id)->first();
            if ($other) {
                throw ValidationException::withMessages(['nom' => "Un candidat « {$other->fullName()} » existe déjà : modification refusée."]);
            }
            $participant->update($new);
        });

        if ($participant->fullName() !== $old) {
            Audit::log('participant_renamed', $participant->fullName(), ['before' => $old]);
        }

        return $participant;
    }

    public function revoke(Invitation $invitation): void
    {
        $invitation->update(['revoked_at' => now()]);
    }
}
