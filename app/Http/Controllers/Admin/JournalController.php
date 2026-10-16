<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Journal d'audit (lecture seule) : les 200 dernières actions, filtrables par type. */
class JournalController extends Controller
{
    public function index(Request $request)
    {
        $f = $request->validate(['action' => ['nullable', 'string', 'max:40']]);
        $action = $f['action'] ?? '';

        $rows = DB::table('audit_logs')->when($action !== '' && array_key_exists($action, Audit::LABELS), fn ($q) => $q->where('action', $action))
            ->orderByDesc('id')->limit(200)->get()->map(function ($r) {
                $r->details = $r->details ? json_decode($r->details, true) : [];

                return $r;
            });

        return view('admin.journal', ['rows' => $rows, 'labels' => Audit::LABELS, 'action' => $action]);
    }
}
