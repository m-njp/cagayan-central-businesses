<?php

namespace App\Http\Controllers\Capitol;

use App\Http\Controllers\Controller;
use App\Http\Requests\FinanceCropRequest;
use App\Models\FinanceFigure;
use App\Models\Municipality;
use App\Services\FinanceCrops;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class FinanceCropController extends Controller
{
    public function __invoke(FinanceCropRequest $request, Municipality $town, int $year, FinanceFigure $figure, FinanceCrops $crops): BinaryFileResponse
    {
        return response()->file($crops->path($request->figure()) ?? abort(404));
    }
}
