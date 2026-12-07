<?php

namespace App\Services;

use App\Data\AskAnswer;
use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskSource;
use App\Data\AskTable;
use App\Data\AskTableCell;
use App\Data\AskTableColumn;
use App\Data\AskTableRow;
use App\Enums\AskAnswerStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Ask Kita's answer cache, on whatever store the app uses (database now, Redis later with no code change). Answers are
 * kept as plain arrays, because the cache refuses to unserialize objects (config/cache.php, serializable_classes), with
 * what the question asked for, so a cached answer still carries the conversation on. A new version key, written when
 * figures are republished or the knowledge is reindexed, retires every cached answer at once.
 */
final class AskAnswerCache
{
    private const string VERSION_KEY = 'ask:version';

    public function forget(): void
    {
        Cache::forever(self::VERSION_KEY, Str::random(12));
    }

    public function key(string ...$parts): string
    {
        return 'ask:answer:'.Cache::get(self::VERSION_KEY, '0').':'.hash('sha256', implode('|', $parts));
    }

    /** @return array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}|null */
    public function get(string $key): ?array
    {
        $cached = Cache::get($key);

        if (! is_array($cached)) {
            return null;
        }

        return [
            'answer' => new AskAnswer(
                status: AskAnswerStatus::from((string) $cached['status']),
                text: (string) $cached['text'],
                sources: array_values(array_map(fn (array $source): AskSource => new AskSource(...$source), $cached['sources'])),
                tables: array_values(array_map(fn (array $table): AskTable => new AskTable(
                    title: $table['title'],
                    columns: array_values(array_map(fn (array $column): AskTableColumn => new AskTableColumn(...$column), $table['columns'])),
                    rows: array_values(array_map(fn (array $row): AskTableRow => new AskTableRow(
                        $row['label'],
                        array_values(array_map(fn (?array $cell): ?AskTableCell => $cell === null ? null : new AskTableCell(...$cell), $row['cells'])),
                    ), $table['rows'])),
                    exact: $table['exact'],
                    note: $table['note'],
                ), $cached['tables'])),
                suggestions: array_values($cached['suggestions']),
            ),
            'figures' => $cached['figures'] === null ? null : new AskFigureQuestion(...$cached['figures']),
            'business' => $cached['business'] === null ? null : new AskBusinessQuestion(...$cached['business']),
        ];
    }

    public function put(string $key, AskAnswer $answer, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business): void
    {
        $plain = json_decode(json_encode([
            'status' => $answer->status->value,
            'text' => $answer->text,
            'sources' => $answer->sources,
            'tables' => $answer->tables,
            'suggestions' => $answer->suggestions,
            'figures' => $figures,
            'business' => $business,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true, flags: JSON_THROW_ON_ERROR);

        Cache::put($key, $plain, now()->addMinutes((int) config('cagayan.ask.cache_minutes')));
    }
}
