<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\LiveBoard;

/** Tableau de bord « en direct » : page + données JSON (interrogées toutes les 5 s). Lecture seule. */
class LiveController extends Controller
{
    public function index()
    {
        return view('admin.live', ['snapshot' => LiveBoard::snapshot()]);
    }

    public function data()
    {
        return response()->json(LiveBoard::snapshot())->header('Cache-Control', 'no-store');
    }
}
