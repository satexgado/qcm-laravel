<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Models\Setting;
use App\Services\Audit;
use App\Services\AttemptAdmin;
use Illuminate\Http\Request;

/** Incidents pendant une session : temps supplémentaire, réouverture, fin de tous les tests, verrouillage des départs. */
class AttemptControlController extends Controller
{
    public function __construct(private AttemptAdmin $admin)
    {
    }

    private function minutes(Request $request, int $max, int $default = 0): int
    {
        return (int) $request->validate(['minutes' => ['required', 'integer', 'min:1', "max:{$max}"]], [
            'minutes.*' => "Indiquez un nombre entier de minutes entre 1 et {$max}.",
        ])['minutes'] ?: $default;
    }

    public function addTime(Request $request, Attempt $attempt)
    {
        $m = $this->minutes($request, AttemptAdmin::MAX_EXTRA_MINUTES);
        try {
            $this->admin->addTime($attempt, $m);
        } catch (\DomainException $e) {
            return back()->with('status', $e->getMessage());
        }
        Audit::log('time_added', $attempt->holderName().' (test n° '.$attempt->id.')', ['minutes' => $m]);

        return back()->with('status', "{$m} minute(s) ajoutée(s) au test de {$attempt->holderName()}.");
    }

    public function reopen(Request $request, Attempt $attempt)
    {
        $m = $this->minutes($request, AttemptAdmin::MAX_REOPEN_MINUTES, 5);
        try {
            $this->admin->reopen($attempt, $m);
        } catch (\DomainException $e) {
            return back()->with('status', $e->getMessage());
        }
        Audit::log('attempt_reopened', $attempt->holderName().' (test n° '.$attempt->id.')', ['minutes_restantes' => $m]);

        return redirect()->route('admin.results.show', $attempt)->with('status', "Test rouvert : {$attempt->holderName()} reprend avec {$m} minute(s). Sa page revient au quiz automatiquement.");
    }

    public function addTimeAll(Request $request)
    {
        $m = $this->minutes($request, AttemptAdmin::MAX_EXTRA_MINUTES);
        $n = $this->admin->addTimeToAll($m);
        Audit::log('time_added', 'tous les tests en cours', ['minutes' => $m, 'tests' => $n]);

        return back()->with('status', "{$m} minute(s) ajoutée(s) à {$n} test(s) en cours.");
    }

    public function closeAll(Request $request)
    {
        $n = $this->admin->closeAll();
        Audit::log('attempts_closed', 'tous les tests en cours', ['tests' => $n]);

        return back()->with('status', "{$n} test(s) en cours terminé(s) et noté(s).");
    }

    public function lock(Request $request)
    {
        $lock = $request->boolean('locked');
        Setting::set('starts_locked', $lock ? '1' : '0');
        Audit::log($lock ? 'starts_locked' : 'starts_unlocked');

        return back()->with('status', $lock ? 'Départs verrouillés : plus aucun nouveau test ne peut démarrer (les tests en cours continuent).' : 'Départs déverrouillés.');
    }
}
