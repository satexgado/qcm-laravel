<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ResultsExport;
use App\Http\Controllers\Controller;
use Maatwebsite\Excel\Facades\Excel;

class ExportController extends Controller
{
    public function xlsx()
    {
        return Excel::download(new ResultsExport, 'Resultats_QCM_'.now()->format('Y-m-d').'.xlsx');
    }
}
