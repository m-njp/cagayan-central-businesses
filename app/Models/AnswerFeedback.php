<?php

namespace App\Models;

use Database\Factories\AnswerFeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One Helpful or Not Helpful vote on an Ask Kita answer. Insert only.
 *
 * @property int $id
 * @property string $question
 * @property string $answer
 * @property string $status
 * @property bool $helpful
 * @property string|null $note
 * @property string $visitor_hash
 * @property Carbon $created_at
 */
#[Fillable(['question', 'answer', 'status', 'helpful', 'note', 'visitor_hash'])]
#[Hidden(['visitor_hash'])]
class AnswerFeedback extends Model
{
    /** @use HasFactory<AnswerFeedbackFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'answer_feedback';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['helpful' => 'boolean', 'created_at' => 'datetime'];
    }
}
