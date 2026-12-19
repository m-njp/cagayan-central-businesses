<?php

namespace App\Actions;

use App\Models\AnswerFeedback;

/** Stores one vote as the visitor saw it. Nothing processes the log; Admins read it and report to the dev team. */
final class RecordAnswerFeedback
{
    public function handle(string $question, string $answer, string $status, bool $helpful, ?string $note, string $visitorHash): AnswerFeedback
    {
        return AnswerFeedback::query()->create([
            'question' => $question,
            'answer' => $answer,
            'status' => $status,
            'helpful' => $helpful,
            'note' => $note,
            'visitor_hash' => $visitorHash,
        ]);
    }
}
