<?php

namespace App\Queries;

use App\Data\Pagination;
use App\Data\SelectOption;
use App\Data\WorkspaceTable;
use Illuminate\Support\Facades\DB;

/** The Ask Kita feedback log, newest first. The visitor hash never leaves the server. */
final class AnswerFeedbackQuery
{
    public const array RATINGS = ['helpful' => 'Helpful', 'not_helpful' => 'Not Helpful'];

    public function get(?string $rating): WorkspaceTable
    {
        $results = DB::table('answer_feedback')
            ->when($rating !== null, fn ($query) => $query->where('helpful', $rating === 'helpful'))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(20, ['id', 'question', 'answer', 'helpful', 'note', 'created_at'])->withQueryString();

        return new WorkspaceTable(
            array_values(array_map(fn ($row) => [
                'id' => (string) $row->id,
                'question' => (string) $row->question,
                'answer' => (string) $row->answer,
                'rating' => $row->helpful ? 'Helpful' : 'Not Helpful',
                'note' => $row->note === null ? null : (string) $row->note,
                'createdAt' => (string) $row->created_at,
            ], $results->items())),
            Pagination::from($results),
            categories: array_map(fn (string $value, string $label) => new SelectOption($value, $label), array_keys(self::RATINGS), array_values(self::RATINGS)),
            filters: ['rating' => $rating],
        );
    }
}
