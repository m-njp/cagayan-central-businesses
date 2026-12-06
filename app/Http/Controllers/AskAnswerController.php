<?php

namespace App\Http\Controllers;

use App\Actions\AnswerQuestion;
use App\Http\Requests\AskQuestionRequest;
use Illuminate\Http\JsonResponse;

/** Ask Kita (plan 26-12-06): the box sends a question and gets the answer back as JSON, with no page visit. */
final class AskAnswerController extends Controller
{
    public function store(AskQuestionRequest $request, AnswerQuestion $answerQuestion): JsonResponse
    {
        return response()->json(['data' => $answerQuestion->handle($request->question(), $request->history(), $request->spoken())]);
    }
}
