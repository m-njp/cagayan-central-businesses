<?php

namespace App\Http\Controllers\Capitol;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportDifferencesPrintoutRequest;
use App\Queries\ReportDifferencesQuery;
use Inertia\Inertia;
use Inertia\Response;

final class ReportDifferencesPrintoutController extends Controller
{
    public function __invoke(ReportDifferencesPrintoutRequest $request, ReportDifferencesQuery $query): Response
    {
        return Inertia::render('capitol/report-differences/printout/index', [
            'printout' => $query->printout($request->integer('year'), $request->town(), $request->families()),
        ]);
    }
}
