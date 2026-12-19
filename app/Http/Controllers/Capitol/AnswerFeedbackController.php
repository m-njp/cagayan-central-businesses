<?php

namespace App\Http\Controllers\Capitol;

use App\Http\Controllers\Controller;
use App\Http\Requests\WorkspaceListRequest;
use App\Queries\AnswerFeedbackQuery;
use Inertia\Inertia;
use Inertia\Response;

final class AnswerFeedbackController extends Controller
{
    public function __invoke(WorkspaceListRequest $request, AnswerFeedbackQuery $query): Response
    {
        return Inertia::render('capitol/answer-feedback/index', ['table' => $query->get($request->input('rating'))]);
    }
}
