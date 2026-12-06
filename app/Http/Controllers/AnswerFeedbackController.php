<?php

namespace App\Http\Controllers;

use App\Actions\RecordAnswerFeedback;
use App\Http\Requests\StoreAnswerFeedbackRequest;
use Illuminate\Http\Response;

/** The Ask Kita box stays open, so a vote returns no content and the box thanks the visitor in place. */
final class AnswerFeedbackController extends Controller
{
    public function store(StoreAnswerFeedbackRequest $request, RecordAnswerFeedback $record): Response
    {
        $record->handle(
            $request->string('question')->toString(),
            $request->string('answer')->toString(),
            $request->string('status')->toString(),
            $request->boolean('helpful'),
            $request->note(),
            $request->submitterHashOrStart(),
        );

        return response()->noContent();
    }
}
