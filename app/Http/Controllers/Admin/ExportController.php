<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ResultsExport;
use App\Http\Controllers\Controller;
use App\Services\TypeFilter;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class ExportController extends Controller
{
    public function xlsx(Request $request)
    {
        $filter = TypeFilter::normalize($request->query('type'));

        return Excel::download(new ResultsExport($filter), 'Resultats_QCM_'.$filter.'_'.now()->format('Y-m-d').'.xlsx');
    }
}
