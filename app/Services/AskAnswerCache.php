<?php

namespace App\Services;

use App\Data\AskAnswer;
use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskOffer;
use App\Data\AskSource;
use App\Data\AskTable;
use App\Data\AskTableCell;
use App\Data\AskTableColumn;
use App\Data\AskTableRow;
use App\Enums\AskAnswerStatus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Ask Kita's answer cache on the configured Cache store using plain arrays only (config/cache.php serializable_classes).
 * The version retires every cached answer when figures are republished, knowledge is reindexed, or the recipe changes:
 * the prompt files, the `cagayan.ask` config, the simulated switch or RECIPE (bump it when answer code changes).
 */
final class AskAnswerCache
{
    private const string VERSION_KEY = 'ask:version';

    private const string RECIPE = '26-12-09-history-moved';

    public function forget(): void
    {
        Cache::forever(self::VERSION_KEY, Str::random(12));
    }

    public function key(string ...$parts): string
    {
        return 'ask:answer:'.$this->version().':'.hash('sha256', implode('|', $parts));
    }

    /** Shared with the knowledge search cache so a reindex or a recipe change clears both. */
    public function version(): string
    {
        return Cache::get(self::VERSION_KEY, '0').'-'.$this->recipe();
    }

    private function recipe(): string
    {
        return once(function (): string {
            $path = resource_path(config('cagayan.ask.knowledge_path'));
            $prompts = array_map(
                fn (string $file): string => (string) hash_file('sha256', $file),
                [...(glob("{$path}/*.txt") ?: []), ...(glob("{$path}/shapes/*.txt") ?: [])],
            );
            $recipe = json_encode([self::RECIPE, config('cagayan.ask'), (bool) config('cagayan.simulated'), $prompts], JSON_THROW_ON_ERROR);

            return substr(hash('sha256', $recipe), 0, 16);
        });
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
                sources: array_values(array_map(fn (array $source): AskSource => new AskSource(...$source), $cached['sources'] ?? [])),
                tables: array_values(array_map(fn (array $table): AskTable => new AskTable(
                    title: $table['title'],
                    columns: array_values(array_map(fn (array $column): AskTableColumn => new AskTableColumn(...$column), $table['columns'])),
                    rows: array_values(array_map(fn (array $row): AskTableRow => new AskTableRow(
                        $row['label'],
                        array_values(array_map(fn (?array $cell): ?AskTableCell => $cell === null ? null : new AskTableCell(...$cell), $row['cells'])),
                    ), $table['rows'])),
                    exact: (bool) ($table['exact'] ?? false),
                    note: $table['note'] ?? null,
                    ranked: (bool) ($table['ranked'] ?? false),
                ), $cached['tables'] ?? [])),
                offers: array_values(array_map(fn (array $offer): AskOffer => new AskOffer((string) $offer['label'], (string) $offer['question'], isset($offer['ask']) ? (string) $offer['ask'] : null), $cached['offers'] ?? [])),
                links: array_values(array_map(fn (array $link): AskSource => new AskSource(...$link), $cached['links'] ?? [])),
            ),
            'figures' => is_array($cached['figures'] ?? null) ? $this->figureQuestion($cached['figures']) : null,
            'business' => is_array($cached['business'] ?? null) ? $this->businessQuestion($cached['business']) : null,
        ];
    }

    public function put(string $key, AskAnswer $answer, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business): void
    {
        $plain = json_decode(json_encode([
            'status' => $answer->status->value,
            'text' => $answer->text,
            'sources' => $answer->sources,
            'links' => $answer->links,
            'tables' => $answer->tables,
            'offers' => $answer->offers,
            'figures' => $figures,
            'business' => $business,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), true, flags: JSON_THROW_ON_ERROR);

        Cache::put($key, $plain, now()->addMinutes((int) config('cagayan.ask.cache_minutes')));
    }

    /** @param  array<string, mixed>  $data */
    private function figureQuestion(array $data): AskFigureQuestion
    {
        return new AskFigureQuestion(
            townIds: array_values(array_map('intval', (array) ($data['townIds'] ?? []))),
            lineCodes: array_values(array_map('strval', (array) ($data['lineCodes'] ?? []))),
            fromYear: (int) $data['fromYear'],
            toYear: (int) $data['toYear'],
            namedSpan: (bool) ($data['namedSpan'] ?? false),
            ranking: (bool) ($data['ranking'] ?? false),
            sortBy: (string) ($data['sortBy'] ?? 'value'),
            sortDirection: (string) ($data['sortDirection'] ?? 'desc'),
            filter: (string) ($data['filter'] ?? 'all'),
            allYears: (bool) ($data['allYears'] ?? false),
        );
    }

    /** @param  array<string, mixed>  $data */
    private function businessQuestion(array $data): AskBusinessQuestion
    {
        return new AskBusinessQuestion(
            townIds: array_values(array_map('intval', (array) ($data['townIds'] ?? []))),
            categoryIds: array_values(array_map('intval', (array) ($data['categoryIds'] ?? []))),
            year: isset($data['year']) ? (int) $data['year'] : null,
            ranking: (bool) ($data['ranking'] ?? false),
            groupBy: (string) ($data['groupBy'] ?? 'category'),
            trends: (bool) ($data['trends'] ?? false),
            industry: isset($data['industry']) ? (string) $data['industry'] : null,
            fromYear: isset($data['fromYear']) ? (int) $data['fromYear'] : null,
            toYear: isset($data['toYear']) ? (int) $data['toYear'] : null,
            sortBy: (string) ($data['sortBy'] ?? 'active'),
        );
    }
}
