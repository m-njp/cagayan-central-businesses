<?php

namespace App\Http\Controllers;

use App\Actions\TranscribeQuestion;
use App\Http\Requests\StoreTranscriptionRequest;
use Illuminate\Http\JsonResponse;

/** Ask Kita voice: the box sends a short recording and gets the words back as JSON. */
final class TranscriptionController extends Controller
{
    public function store(StoreTranscriptionRequest $request, TranscribeQuestion $transcribeQuestion): JsonResponse
    {
        return response()->json(['data' => $transcribeQuestion->handle($request->audio())]);
    }
}
