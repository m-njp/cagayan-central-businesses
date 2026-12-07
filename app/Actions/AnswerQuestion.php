<?php

namespace App\Actions;

use App\Data\AskAnswer;
use App\Data\AskBusinessCounts;
use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskFigureRow;
use App\Data\AskFigureSpan;
use App\Data\AskFinanceContext;
use App\Data\AskKnowledgeEntry;
use App\Data\AskReading;
use App\Data\AskSource;
use App\Data\AskTable;
use App\Enums\AskAct;
use App\Enums\AskAnswerStatus;
use App\Enums\AskQuestionKind;
use App\Enums\AskTopic;
use App\Queries\AskBusinessCountsQuery;
use App\Queries\AskFinanceContextQuery;
use App\Services\AskAnswerCache;
use App\Services\AskDailyCap;
use App\Services\AskFigureIntent;
use App\Services\AskKnowledge;
use App\Services\AskNumberCheck;
use App\Services\AskSuggestions;
use App\Services\AskTables;
use App\Services\AskThread;
use App\Services\FinanceYears;
use App\Services\GroqChat;
use App\Services\PesoFormat;
use App\Services\SpokenAnswers;
use App\Services\UpstashVector;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Answers one Ask Kita question (plan 26-12-06) with at most one model call. Fixed replies cost nothing: the off
 * switch, refusals, greetings, years Kita does not have, a ranking with no line, cached answers, and a follow-up that
 * only asks for a table or exact amounts. Otherwise the closest knowledge entries, the verified figures and business
 * counts the question names go to Groq with the answer shape for its kind. Tables are built from SQL and never written
 * by the model. The model may do basic math; an answer with a number that is neither given nor a simple result of
 * given numbers is replaced by the verified figures.
 */
final class AnswerQuestion
{
    private const array STOP_WORDS = ['what', 'which', 'where', 'when', 'does', 'doing', 'about', 'with', 'from', 'this', 'that', 'there', 'have', 'much', 'many', 'paano', 'saan', 'kailan', 'yung'];

    public function __construct(
        private readonly UpstashVector $vector,
        private readonly AskKnowledge $knowledge,
        private readonly AskFigureIntent $intent,
        private readonly AskFinanceContextQuery $finance,
        private readonly AskBusinessCountsQuery $businesses,
        private readonly GroqChat $chat,
        private readonly AskDailyCap $dailyCap,
        private readonly SpokenAnswers $spoken,
        private readonly AskThread $thread,
        private readonly AskAnswerCache $cache,
        private readonly AskTables $tables,
        private readonly AskNumberCheck $numbers,
        private readonly AskSuggestions $suggestions,
        private readonly PesoFormat $pesos,
        private readonly FinanceYears $financeYears,
    ) {}

    /** Called when figures are republished or the knowledge is reindexed, so no cached answer outlives its facts. */
    public static function forgetCachedAnswers(): void
    {
        app(AskAnswerCache::class)->forget();
    }

    /**
     * Busy and off replies are read by the browser voice: they spend nothing and say Kita cannot answer right now. A
     * spoken question (Talk With Kita) asks for a two-sentence answer, which is written and voiced faster.
     */
    public function handle(string $question, ?string $threadToken = null, bool $spoken = false): AskAnswer
    {
        $turns = $this->thread->open($threadToken);
        ['answer' => $answer, 'figures' => $figures, 'business' => $business] = $this->answer($question, $turns, $spoken);

        if (in_array($answer->status, [AskAnswerStatus::Busy, AskAnswerStatus::Off], true)) {
            return $answer;
        }

        $thread = $answer->status === AskAnswerStatus::Refused ? null : $this->thread->seal($turns, $question, $answer->text, $figures, $business);

        return new AskAnswer($answer->status, $answer->text, $answer->sources, $this->spoken->register($answer->text), $answer->tables, $answer->suggestions, $thread);
    }

    /**
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     * @return array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}
     */
    private function answer(string $question, array $turns, bool $spoken): array
    {
        if (! config('cagayan.ask.enabled')) {
            return $this->fixed(AskAnswerStatus::Off, __('Ask Kita is off right now. Try again later.'));
        }

        foreach (config('cagayan.ask.refuse_patterns') as $reason => $pattern) {
            if (preg_match($pattern, $question) === 1) {
                return $this->fixed(AskAnswerStatus::Refused, match ($reason) {
                    'private' => __('Kita never shares a single business\'s sales, owner or contact details. You can ask about a town\'s government finances or how to use Kita.'),
                    'personal' => __('Please leave out personal details such as email addresses, phone numbers or TINs. Kita does not need them to answer.'),
                    default => __('I can only answer questions about Kita, Cagayan\'s government finances and businesses, and starting a business.'),
                });
            }
        }

        $previous = $turns === [] ? null : $turns[array_key_last($turns)];
        $reading = $this->intent->reading($question, $previous['figures'] ?? null, $previous['business'] ?? null);

        if ($reading->act === AskAct::Greeting && $turns === []) {
            return $this->fixed(AskAnswerStatus::Answered, __('Hello, I am Kita. Ask me about a town\'s government finances, how towns compare, businesses in Cagayan, or how to use Kita.'), $this->suggestions->defaults());
        }

        $format = ['table' => $reading->table, 'exact' => $reading->exact, 'expound' => $reading->expound];
        $formatOnly = $previous !== null && ($previous['figures'] !== null || $previous['business'] !== null) && $reading->act === AskAct::FormatChange;
        $business = $this->businessQuestion($reading, $previous, $formatOnly);
        $figures = $business !== null ? null : $this->figureQuestion($reading, $previous, $formatOnly);
        $kind = $this->kind($reading, $figures, $business);

        $unpublished = $this->intent->unpublishedYears($reading->years);

        // Every year the question names is one Kita does not have: say which years it has rather than read others.
        if ($unpublished !== [] && $figures !== null && count($reading->years) === count($unpublished)) {
            $first = $this->financeYears->publishedFirstYear();
            $last = $this->financeYears->publishedLastYear();

            return $this->fixed(AskAnswerStatus::NotFound, __('Kita has verified government figures from FY:first to FY:last. FY:years is not published yet.', [
                'first' => $first, 'last' => $last, 'years' => implode(' and FY', $unpublished),
            ]), $figures->townIds === [] ? $this->suggestions->rankingLines() : $this->suggestions->forTown($figures->townIds[0]));
        }

        if ($figures === null && $business === null && $reading->ranking && $reading->townIds === [] && $kind === AskQuestionKind::General) {
            return $this->fixed(AskAnswerStatus::Clarify, __('Rank the towns by which line? Income, Expenses and Net Income are the most asked.'), $this->suggestions->rankingLines());
        }

        $cacheKey = $this->cache->key(Str::lower($this->plain($question)), $this->thread->signature($turns), $spoken ? 'spoken' : 'typed');
        $cached = $this->cache->get($cacheKey);

        if ($cached !== null) {
            return $cached;
        }

        // "Thanks" or "hello" mid-conversation is talk, never a search.
        if ($reading->act === AskAct::Greeting) {
            return $this->talk($reading, $question, $turns, $spoken, $cacheKey);
        }

        $finance = $figures === null ? null : $this->finance->get($figures);
        $counts = $business === null ? null : $this->businesses->get($business);

        if ($business !== null && ($counts === null || $counts->rows === [])) {
            return $this->remember($cacheKey, $this->fixed(AskAnswerStatus::NotFound, __('Kita does not have business counts for that yet. It is still gathering business records.'), $this->suggestions->defaults($question)), null, $business);
        }

        $tables = $this->tablesFor($finance, $counts, $format, $formatOnly);

        if ($formatOnly && $tables !== []) {
            $text = $format['table'] ? __('Here is the table.') : __('Here are the exact amounts.');

            return $this->remember($cacheKey, new AskAnswer(AskAnswerStatus::Answered, $this->withNotes($text, $counts, $tables, $spoken), $this->sources([], $finance, $text, $tables), tables: $tables, suggestions: $this->suggestions->for($kind, $figures, $business, $tables, true, $question)), $figures, $business);
        }

        $entries = $this->entries($question, $reading->followsPrevious ? $previous['question'] ?? null : null, $this->glossary($reading->terms), $finance === null && $counts === null);

        if ($entries === [] && $finance === null && $counts === null) {
            return $turns === []
                ? $this->remember($cacheKey, $this->notFound($reading, $question, $turns), null, null)
                : $this->talk($reading, $question, $turns, $spoken, $cacheKey);
        }

        if (! $this->dailyCap->take()) {
            return $this->busy();
        }

        $context = $this->context($entries, $finance, $counts, $tables, $format['exact'], $spoken);

        try {
            [$text, $used] = $this->cited($this->chat->complete(
                $this->messages($context, $question, $turns, $kind, $spoken, $format['expound']),
                $format['expound'] && ! $spoken ? (int) config('cagayan.ask.max_completion_tokens_expound') : null,
            ));
            // The model marks a reply that says Kita does not have what was asked; its figures and tables then stay out.
            $missing = preg_match('/\bMISSING:/', $text) === 1;
            $text = $this->clean((string) preg_replace('/\**\bMISSING:\**\s*/', '', $text));

            if ($spoken) {
                $text = implode(' ', array_slice(preg_split('/(?<=[.?])\s+/u', $text) ?: [], 0, (int) config('cagayan.ask.spoken_sentences_max')));
            }
        } catch (RequestException $exception) {
            if ($exception->response->status() === 429) {
                return $this->busy();
            }

            Log::warning('Ask Kita model call failed', ['status' => $exception->response->status()]);

            return $this->facts($entries, $finance, $counts, $figures, $business, $kind, $question, $spoken);
        } catch (Throwable $exception) {
            Log::warning('Ask Kita model call failed', ['error' => class_basename($exception)]);

            return $this->facts($entries, $finance, $counts, $figures, $business, $kind, $question, $spoken);
        }

        $given = $context.' '.$question.' '.implode(' ', array_column($turns, 'digest'));

        $unverified = $text === '' ? '(empty answer)' : $this->numbers->unverified($text, $given);

        // The figures stay in the thread, so "what about its Liabilities?" can follow a reply that had none.
        if ($missing) {
            $reply = $unverified === null
                ? new AskAnswer(AskAnswerStatus::NotFound, $text, suggestions: $figures !== null && $figures->townIds !== [] ? $this->suggestions->forTown($figures->townIds[0]) : $this->suggestions->defaults($question))
                : $this->notFound($reading, $question, $turns)['answer'];

            return $this->remember($cacheKey, $reply, $figures, $business);
        }

        if ($unverified !== null) {
            // Public figures only: the number the model wrote that nothing it was given supports.
            Log::info('Ask Kita answer failed the number check', ['number' => $unverified, 'kind' => $kind->value]);

            return $this->remember($cacheKey, $this->facts($entries, $finance, $counts, $figures, $business, $kind, $question, $spoken)['answer'], $figures, $business);
        }

        $usedEntries = $used === null ? $entries : array_values(array_filter($entries, fn (array $entry): bool => in_array($entry['title'], $used, true)));

        return $this->remember($cacheKey, new AskAnswer(
            AskAnswerStatus::Answered,
            $this->withNotes($text, $counts, $tables, $spoken),
            $this->sources($usedEntries, $finance, $text, $tables),
            tables: $tables,
            suggestions: $this->suggestions->for($kind, $figures, $business, $tables, $format['exact'], $question),
        ), $figures, $business);
    }

    /** @param  array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}|null  $previous */
    private function figureQuestion(AskReading $reading, ?array $previous, bool $formatOnly): ?AskFigureQuestion
    {
        if ($formatOnly) {
            return $previous['figures'] ?? null;
        }

        return $this->intent->figures($reading, $reading->followsPrevious ? $previous['figures'] ?? null : null);
    }

    /**
     * Business counts when the message is about businesses or names a Business Category and no finance line, or
     * follows a business answer. Towns, a year and a ranking narrow it the way they narrow figures.
     *
     * @param  array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}|null  $previous
     */
    private function businessQuestion(AskReading $reading, ?array $previous, bool $formatOnly): ?AskBusinessQuestion
    {
        if ($formatOnly) {
            return $previous['business'] ?? null;
        }

        $asks = ($reading->topic === AskTopic::Businesses || $reading->categoryIds !== []) && $reading->topic !== AskTopic::StartBusiness;
        $before = $reading->followsPrevious ? $previous['business'] ?? null : null;

        if ((! $asks && $before === null) || $reading->lineCodes !== []) {
            return null;
        }

        return new AskBusinessQuestion(
            townIds: $reading->townIds !== [] ? $reading->townIds : ($reading->province ? [] : ($before->townIds ?? [])),
            categoryIds: $reading->categoryIds !== [] ? $reading->categoryIds : ($before->categoryIds ?? []),
            year: $reading->years[0] ?? $before?->year,
            ranking: $reading->ranking || ($reading->townIds === [] && ($before->ranking ?? false)),
        );
    }

    private function kind(AskReading $reading, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business): AskQuestionKind
    {
        return match (true) {
            $business !== null => AskQuestionKind::Business,
            $figures !== null && ($figures->ranking || count($figures->townIds) > 1) => AskQuestionKind::Compare,
            $figures !== null => AskQuestionKind::Figures,
            $reading->topic === AskTopic::StartBusiness => AskQuestionKind::StartBusiness,
            $reading->terms !== [] || $reading->topic === AskTopic::Glossary => AskQuestionKind::Glossary,
            default => AskQuestionKind::General,
        };
    }

    /**
     * A table when asked for, or when the figures are more than a sentence holds; business counts with more than one row.
     *
     * @param  array{table: bool, exact: bool, expound: bool}  $format
     * @return list<AskTable>
     */
    private function tablesFor(?AskFinanceContext $finance, ?AskBusinessCounts $counts, array $format, bool $formatOnly): array
    {
        $tables = [];

        if ($finance !== null && ($format['table'] || $formatOnly || count($finance->rows) >= (int) config('cagayan.ask.table_cells_min'))) {
            $tables = $this->tables->finance($finance, $format['exact']);
        }

        if ($counts !== null && ($format['table'] || count($counts->rows) > 1)) {
            $tables[] = $this->tables->business($counts);
        }

        return $tables;
    }

    /**
     * The closest knowledge entries from Upstash, or a plain word match over the same entries when Upstash is not set
     * up or does not answer. A follow-up searches with the question before it, and a glossary term also searches with
     * its other names; the term's own entry is always included. Results are cached by search text.
     *
     * @param  list<array{entry: AskKnowledgeEntry, aliases: list<string>}>  $terms
     * @return list<array{title: string, text: string, page: ?string, source_url: ?string}>
     */
    private function entries(string $question, ?string $previousQuestion, array $terms, bool $defineTerms): array
    {
        $search = trim(implode(' ', [$previousQuestion ?? '', $question, ...array_merge(...array_map(fn (array $term): array => $term['aliases'], $terms))]));
        $found = $this->search($search, $question);

        // A figure question names its line ("Aparri income") without asking what it means, so only other questions are
        // always given the definition.
        foreach ($defineTerms ? $terms : [] as $term) {
            if (! in_array($term['entry']->title, array_column($found, 'title'), true)) {
                array_unshift($found, $this->row($term['entry']));
            }
        }

        return $found;
    }

    /** @return list<array{title: string, text: string, page: ?string, source_url: ?string}> */
    private function search(string $search, string $question): array
    {
        if (! $this->vector->configured()) {
            return $this->wordMatches($question);
        }

        $key = 'ask:search:'.hash('sha256', (string) config('cagayan.ask.namespace').'|'.Str::lower($this->plain($search)));
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $this->found($cached);
        }

        try {
            $matches = $this->vector->query((string) config('cagayan.ask.namespace'), $search, (int) config('cagayan.ask.top_k'));
        } catch (Throwable $exception) {
            Log::warning('Ask Kita search fell back to word matching', ['error' => class_basename($exception)]);

            return $this->wordMatches($question);
        }

        $floor = max((float) config('cagayan.ask.similarity_min'), ($matches[0]['score'] ?? 0.0) - (float) config('cagayan.ask.similarity_window'));
        $found = $this->found(array_map(fn (array $match): array => (array) $match['metadata'], array_filter($matches, fn (array $match): bool => $match['score'] >= $floor)));
        Cache::put($key, $found, now()->addMinutes((int) config('cagayan.ask.search_cache_minutes')));

        return $found;
    }

    /**
     * Search results as the context reads them, from Upstash metadata or the search cache.
     *
     * @param  array<mixed>  $rows
     * @return list<array{title: string, text: string, page: ?string, source_url: ?string}>
     */
    private function found(array $rows): array
    {
        return array_values(array_map(fn (mixed $row): array => [
            'title' => (string) ($row['title'] ?? ''),
            'text' => (string) ($row['text'] ?? ''),
            'page' => isset($row['page']) ? (string) $row['page'] : null,
            'source_url' => isset($row['source_url']) ? (string) $row['source_url'] : null,
        ], array_filter($rows, is_array(...))));
    }

    /**
     * The glossary entries of the terms the reading names.
     *
     * @param  list<string>  $titles
     * @return list<array{entry: AskKnowledgeEntry, aliases: list<string>}>
     */
    private function glossary(array $titles): array
    {
        return array_values(array_filter(once(fn (): array => $this->knowledge->glossary()), fn (array $term): bool => in_array($term['entry']->title, $titles, true)));
    }

    /** @return list<array{title: string, text: string, page: ?string, source_url: ?string}> */
    private function wordMatches(string $question): array
    {
        $words = array_diff(array_filter(explode(' ', $this->plain($question)), fn (string $word): bool => strlen($word) > 3), self::STOP_WORDS);

        if ($words === []) {
            return [];
        }

        $scored = collect($this->knowledge->load()['entries'])
            ->map(function (AskKnowledgeEntry $entry) use ($words): array {
                $text = ' '.$this->plain($entry->embeddedText()).' ';

                return ['entry' => $entry, 'score' => count(array_filter($words, fn (string $word): bool => str_contains($text, " {$word} ")))];
            })
            ->filter(fn (array $match): bool => $match['score'] > 0)
            ->sortByDesc('score')
            ->take((int) config('cagayan.ask.top_k'));

        return array_values($scored->map(fn (array $match): array => $this->row($match['entry']))->all());
    }

    /** @return array{title: string, text: string, page: ?string, source_url: ?string} */
    private function row(AskKnowledgeEntry $entry): array
    {
        return ['title' => $entry->title, 'text' => $entry->text, 'page' => $entry->page, 'source_url' => $entry->sourceUrl];
    }

    /**
     * The model's context, compact: entries as one line each, figures as a pipe table with amounts in words (or exact
     * when asked), business counts the same way, and one line naming any table shown under the answer. Over a ranking
     * table the model gets only the leaders and the lowest: given every town, it listed them all, out of order.
     *
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries
     * @param  list<AskTable>  $tables
     */
    private function context(array $entries, ?AskFinanceContext $finance, ?AskBusinessCounts $counts, array $tables, bool $exact, bool $spoken): string
    {
        $sections = [];

        if ($entries !== []) {
            $sections[] = "KITA KNOWLEDGE\n".implode("\n", array_map(fn (array $entry): string => "[{$entry['title']}] {$entry['text']}", $entries));
        }

        if ($finance !== null) {
            $sections[] = "VERIFIED GOVERNMENT FIGURES (COA audit reports)\nTown|Line|FY|Amount|Change from year before|Note\n".implode("\n", $this->figureLines($finance, $exact, $tables !== []));

            if ($finance->notAvailable !== []) {
                $sections[] = 'NOT AVAILABLE (no verified figure): '.Str::limit(implode('; ', $finance->notAvailable), 600);
            }
        }

        if ($counts !== null) {
            $sections[] = "BUSINESS COUNTS ({$counts->scope}, {$counts->year}, simulated data)\n{$counts->groupedBy}|Active|New|Closed\n"
                .implode("\n", array_map(fn ($row): string => "{$row->label}|{$row->active}|{$row->new}|{$row->closed}", $counts->rows))
                // The total is given so the model quotes it instead of adding a column, which the number check cannot follow.
                ."\nTotal|".implode('|', array_map(fn (string $count): int => array_sum(array_column($counts->rows, $count)), ['active', 'new', 'closed']));
        }

        if ($tables !== []) {
            $ranked = $finance !== null && count($this->leaders($finance->rows)) < count($finance->rows);
            $towns = $finance === null ? 0 : count(array_unique(array_map(fn (AskFigureRow $row): string => $row->town, array_filter($finance->rows, fn (AskFigureRow $row): bool => $row->reportingTowns === null))));
            $sections[] = 'TABLE: shown under your answer: '.implode('; ', array_map(fn (AskTable $table): string => $table->title, $tables)).'.'
                .($ranked ? " It ranks all {$towns} reporting towns from highest to lowest. The figures above are its ".config('cagayan.ask.context_towns_max').' highest and its lowest for each year. Name the highest and the lowest, and say the table has the rest; do not list the others.' : '');
        }

        return implode("\n\n", $sections);
    }

    /** @return list<string> */
    private function figureLines(AskFinanceContext $finance, bool $exact, bool $leadersOnly): array
    {
        $lines = array_map(fn (AskFigureSpan $span): string => "{$span->town}|{$span->line}|FY{$span->fromYear} to FY{$span->toYear}|{$this->amount($span->fromValue, $exact)} to {$this->amount($span->toValue, $exact)}|{$this->movement($span->change, $span->percentChange, $exact)}|span", $finance->spans);

        foreach ($leadersOnly ? $this->leaders($finance->rows) : $finance->rows as $row) {
            $lines[] = $this->rowLine($row, $exact);
        }

        return $lines === [] ? ['None published for these years.'] : $lines;
    }

    /**
     * A ranking the visitor sees in a table needs only its top towns, its lowest and the Sum in the model's context:
     * given every town, the model listed them all, out of order, typed or spoken.
     *
     * @param  list<AskFigureRow>  $rows
     * @return list<AskFigureRow>
     */
    private function leaders(array $rows): array
    {
        $max = (int) config('cagayan.ask.context_towns_max');

        return array_values(collect($rows)->groupBy(fn (AskFigureRow $row): string => "{$row->line}|{$row->fiscalYear}")->flatMap(function ($group) use ($max): array {
            [$sums, $towns] = $group->partition(fn (AskFigureRow $row): bool => $row->reportingTowns !== null);

            if ($towns->count() <= $max + 1) {
                return $group->all();
            }

            $ranked = $towns->sort(fn (AskFigureRow $a, AskFigureRow $b): int => bccomp($this->pesos->decimal($b->value), $this->pesos->decimal($a->value), 2))->values();

            return [...$sums->all(), ...$ranked->take($max)->all(), ...$ranked->slice(-1)->all()];
        })->all());
    }

    private function rowLine(AskFigureRow $row, bool $exact): string
    {
        $change = match (true) {
            $row->change !== null && $row->comparable => $this->movement($row->change, $row->percentChange, $exact),
            $row->change !== null => 'not comparable',
            default => '',
        };
        $notes = array_filter([
            $row->rank === null ? null : "rank {$row->rank} of {$row->rankedOf} by Income",
            $row->reportingTowns === null ? null : "{$row->reportingTowns} of {$row->totalTowns} towns reporting",
            $row->restatedIn === null ? null : "restated in FY{$row->restatedIn} report",
        ]);

        return "{$row->town}|{$row->line}|FY{$row->fiscalYear}|{$this->amount($row->value, $exact)}|{$change}|".implode(', ', $notes);
    }

    private function amount(string $value, bool $exact): string
    {
        return $this->pesos->accounting($value, $exact);
    }

    private function movement(string $change, ?string $percent, bool $exact): string
    {
        $direction = match (bccomp($this->pesos->decimal($change), '0', 2)) {
            1 => 'up',
            -1 => 'down',
            default => 'unchanged',
        };

        if ($direction === 'unchanged') {
            return $direction;
        }

        $size = ltrim($change, '-');

        return "{$direction} ".($exact ? $this->pesos->exact($size) : $this->pesos->words($size)).($percent === null ? '' : ' ('.ltrim($percent, '-').'%)');
    }

    /**
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     * @return list<array{role: string, content: string}>
     */
    private function messages(string $context, string $question, array $turns, AskQuestionKind $kind, bool $spoken, bool $expound): array
    {
        $path = resource_path(config('cagayan.ask.knowledge_path'));
        $parts = [trim(File::get("{$path}/instructions.txt"))];
        $shape = "{$path}/shapes/{$kind->value}.txt";

        if (File::exists($shape)) {
            $parts[] = trim(File::get($shape));
        }

        $parts[] = $spoken
            ? trim(File::get("{$path}/spoken.txt"))
            : 'LENGTH: about '.config('cagayan.ask.answer_words.'.($expound ? 'expound' : 'default')).' words'.($expound ? ', explaining each point.' : '; enough to answer fully, no padding.');

        $messages = [['role' => 'system', 'content' => implode("\n\n", $parts)."\n\nCONTEXT\n{$context}"]];

        foreach ($turns as $turn) {
            $messages[] = ['role' => 'user', 'content' => $turn['question']];
            $messages[] = ['role' => 'assistant', 'content' => $turn['digest']];
        }

        $messages[] = ['role' => 'user', 'content' => $question];

        return $messages;
    }

    /**
     * The model names the knowledge entries it drew on as "USED: [Title] [Title]", usually on a last line but sometimes
     * at the end of a sentence. Returns the answer with every such mention removed, and the titles, or null when there
     * is none, so every matched entry stays a source.
     *
     * @return array{string, ?list<string>}
     */
    private function cited(string $reply): array
    {
        // Titles may be separated by spaces, commas or "and": "USED: [Income], [What Kita Is]."
        $pattern = '/\s*\bUSED:\s*((?:\[[^\]\n]*\](?:[\s,;.]|\band\b)*)+|none\b\.?)/i';

        if (preg_match_all($pattern, $reply, $matches) === 0) {
            return [$reply, null];
        }

        preg_match_all('/\[([^\]\n]+)\]/', implode(' ', $matches[1]), $titles);

        return [trim((string) preg_replace($pattern, '', $reply)), array_map('trim', $titles[1])];
    }

    /**
     * What the box renders (design.md, "Ask Kita Answers"): sentences, **bold**, "- " bullets and "1. " steps. Headings,
     * tables, links, images, code and HTML are taken out, and so are em and en dashes, exclamation marks and "FY2014-2025".
     */
    private function clean(string $text): string
    {
        $text = (string) preg_replace('/<[^>]+>/', '', $text);
        $text = (string) preg_replace('/^\s*\|.*\|\s*$\n?/m', '', $text);
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $text);
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/', '$1', $text);
        $text = (string) preg_replace('#https?://\S+#', '', $text);
        $text = (string) preg_replace('/^\s{0,3}#{1,6}\s*/m', '', $text);
        $text = (string) preg_replace('/^\s*[*+]\s+/m', '- ', $text);
        // Models also write non-breaking and figure hyphens (U+2010 to U+2012) and a minus sign; all read as a hyphen here.
        $text = str_replace(['`', '__', '—', '–', '‐', '‑', '‒', '−', "\u{202F}", "\u{00A0}", ' → ', '→'], ['', '', ', ', '-', '-', '-', '-', '-', ' ', ' ', ' to ', ' to '], $text);
        $text = (string) preg_replace('/(?<!\*)\*(?!\*)/', '', $text);
        $text = (string) preg_replace('/(FY)?((?:19|20)\d\d)\s*-\s*(FY)?((?:19|20)\d\d)/', '$1$2 to $1$4', $text);
        $text = (string) preg_replace('/!+/', '.', $text);
        // Bold marks one figure; a line in bold from end to end is a title or a shouted sentence, so it reads plain.
        $text = (string) preg_replace('/^(\s*(?:- |\d+\. )?)\*\*([^*\n]+)\*\*\s*$/m', '$1$2', $text);
        $text = (string) preg_replace('/[ \t]+$/m', '', $text);

        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /**
     * The server's own lines after the model's: business counts are simulated for now, and a spoken answer says where
     * its table went, since Kita's voice never reads table rows.
     *
     * @param  list<AskTable>  $tables
     */
    private function withNotes(string $text, ?AskBusinessCounts $counts, array $tables, bool $spoken): string
    {
        if ($counts !== null) {
            $text .= "\n\n".__('These business counts are simulated for now while Kita gathers business records.');
        }

        if ($spoken && $tables !== []) {
            $text .= ' '.__('I put the table in the chat.');
        }

        return $text;
    }

    /**
     * Used when the model is unavailable or quoted a number it could not have worked out: a plain lead line and the
     * tables, which hold the verified figures, or the closest entry's text.
     *
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries
     * @return array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}
     */
    private function facts(array $entries, ?AskFinanceContext $finance, ?AskBusinessCounts $counts, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business, AskQuestionKind $kind, string $question, bool $spoken): array
    {
        $tables = [
            ...($finance === null ? [] : $this->tables->finance($finance, false)),
            ...($counts === null ? [] : [$this->tables->business($counts)]),
        ];

        $text = match (true) {
            $counts !== null && $finance === null => __('These are the business counts Kita has for your question.'),
            $tables !== [] => __('These are the verified figures Kita has for your question.'),
            $finance !== null => __('Kita has no verified figures for those years.'),
            default => $entries[0]['text'] ?? __('I do not have that in Kita yet.'),
        };

        return [
            'answer' => new AskAnswer(
                AskAnswerStatus::Answered,
                $this->withNotes($text, $counts, $tables, $spoken),
                $this->sources($tables === [] ? array_slice($entries, 0, 1) : [], $finance, $text, $tables),
                tables: $tables,
                suggestions: $this->suggestions->for($kind, $figures, $business, $tables, false, $question),
            ),
            'figures' => $figures,
            'business' => $business,
        ];
    }

    /**
     * One link per knowledge entry the answer used, then the COA report behind each figure the answer quotes or its
     * tables show. When more reports are behind a table than fit, one link to the Economy page's COA Sources replaces them.
     *
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries
     * @param  list<AskTable>  $tables
     * @return list<AskSource>
     */
    private function sources(array $entries, ?AskFinanceContext $finance, string $answer, array $tables): array
    {
        $max = (int) config('cagayan.ask.sources_max');
        $sources = [];

        foreach ($entries as $entry) {
            $url = $entry['source_url'] ?? ($entry['page'] === null ? null : route($entry['page'], absolute: false));

            if ($url !== null) {
                $sources[$url] ??= new AskSource($entry['title'], $url);
            }
        }

        $shown = collect($tables)->flatMap(fn (AskTable $table): array => array_map(fn ($row): string => $row->label, $table->rows))->all();
        $reports = [];

        foreach ($finance === null ? [] : $finance->rows as $row) {
            if ($row->sourceUrl !== null && ($this->quotes($row, $answer) || in_array($row->town, $shown, true) || in_array($row->line, $shown, true))) {
                $reports[$row->sourceUrl] ??= new AskSource("{$row->town} FY{$row->fiscalYear} COA Report", $row->sourceUrl);
            }
        }

        if (count($sources) + count($reports) > $max) {
            $reports = [new AskSource(__('COA Sources on the Economy Page'), route('public.economic-performance', absolute: false))];
        }

        return array_slice(array_values([...$sources, ...$reports]), 0, $max);
    }

    /** A row counts as quoted when the answer repeats its amount in any form, or names its town and its fiscal year. */
    private function quotes(AskFigureRow $row, string $answer): bool
    {
        $written = array_map(fn (array $number): float => $number['value'], $this->numbers->numbers($answer));

        foreach ([$this->pesos->words($row->value), $this->pesos->exact($row->value)] as $form) {
            foreach ($this->numbers->numbers($form) as $number) {
                foreach ($written as $value) {
                    if (abs($value - $number['value']) <= $number['tolerance']) {
                        return true;
                    }
                }
            }
        }

        $plainAnswer = ' '.Str::lower(Str::ascii($answer)).' ';
        $town = Str::lower(Str::ascii((string) preg_replace('/ City$/', '', $row->town)));

        return str_contains($plainAnswer, $town) && str_contains($plainAnswer, (string) $row->fiscalYear);
    }

    /**
     * A message mid-conversation that nothing Kita holds answers: thanks, praise, a correction, small talk or something
     * outside Kita (owner, 26-12-06: "Yes, use 120b"). The answer model replies from the conversation alone, in the
     * visitor's language, and suggests a next question; it gets no knowledge and no figures. The thread keeps the
     * figures it was on, so "Show Exact Amounts" still works after "that is wrong". A first message like this gets the
     * fixed not found reply, which costs nothing, and so does a reply that fails or names a number nothing supports.
     *
     * @param  non-empty-list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     * @return array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}
     */
    private function talk(AskReading $reading, string $question, array $turns, bool $spoken, string $cacheKey): array
    {
        $previous = $turns[array_key_last($turns)];
        $figures = $previous['figures'];
        $business = $previous['business'];

        if (! $this->dailyCap->take()) {
            return $this->busy();
        }

        try {
            [$text] = $this->cited($this->chat->complete($this->messages('', $question, $turns, AskQuestionKind::Talk, $spoken, false)));
            $text = $this->clean((string) preg_replace('/\**\bMISSING:\**\s*/', '', $text));
        } catch (RequestException $exception) {
            if ($exception->response->status() === 429) {
                return $this->busy();
            }

            Log::warning('Ask Kita model call failed', ['status' => $exception->response->status()]);
            $text = '';
        } catch (Throwable $exception) {
            Log::warning('Ask Kita model call failed', ['error' => class_basename($exception)]);
            $text = '';
        }

        $given = implode(' ', [$question, ...array_column($turns, 'question'), ...array_column($turns, 'digest')]);

        if ($text === '' || ! $this->numbers->passes($text, $given)) {
            return [...$this->notFound($reading, $question, $turns), 'figures' => $figures, 'business' => $business];
        }

        if ($spoken) {
            $text = implode(' ', array_slice(preg_split('/(?<=[.?])\s+/u', $text) ?: [], 0, (int) config('cagayan.ask.spoken_sentences_max')));
        }

        return $this->remember($cacheKey, new AskAnswer(
            AskAnswerStatus::Answered,
            $text,
            suggestions: $figures !== null || $business !== null
                ? $this->suggestions->for(AskQuestionKind::Talk, $figures, $business, [], false, $question)
                : $this->suggestions->defaults($question),
        ), $figures, $business);
    }

    /**
     * A reply when nothing Kita holds answers the question, worded differently from the reply before it, so several
     * questions in a row outside Kita do not read as the same sentence.
     *
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     * @return array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}
     */
    private function notFound(AskReading $reading, string $question, array $turns): array
    {
        if ($reading->townIds !== []) {
            $town = $this->suggestions->townName($reading->townIds[0]);

            return $this->fixed(AskAnswerStatus::NotFound, $this->vary([
                __('I do not have that for :town yet. I can give :town\'s government Income, Expenses, Net Income, Assets, Liabilities and budget lines by year, and compare it with other towns.', ['town' => $town]),
                __('Kita does not have that for :town yet. Ask for its Income, Expenses or Liabilities by year, or how it compares with other towns.', ['town' => $town]),
                __('That is not something I have for :town yet. I can show its government finances from the COA reports, or compare it with another town.', ['town' => $town]),
            ], $turns), $this->suggestions->forTown($reading->townIds[0]));
        }

        return $this->fixed(AskAnswerStatus::NotFound, $this->vary([
            __('I do not have that in Kita yet. You can ask about a town\'s government finances, how towns compare, businesses in Cagayan, what a figure means, or how to use a page.'),
            __('That is outside what Kita knows for now. I can help with a town\'s finances from the COA reports, how towns compare, and terms such as Net Income.'),
            __('I cannot answer that one yet. Try a town\'s Income or Liabilities, a ranking of towns, or what a COA term means.'),
            __('Kita does not cover that yet. I am best with the finances of Cagayan\'s towns, comparing towns, and finding your way around Kita.'),
        ], $turns), $this->suggestions->defaults($question));
    }

    /**
     * The first wording, then the next one each turn, skipping the wording the previous reply used.
     *
     * @param  non-empty-list<string>  $wordings
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     */
    private function vary(array $wordings, array $turns): string
    {
        $previous = $turns === [] ? '' : $turns[array_key_last($turns)]['digest'];
        $count = count($wordings);

        for ($step = 0; $step < $count; $step++) {
            $wording = $wordings[(count($turns) + $step) % $count];

            if (! str_starts_with($previous, Str::limit($wording, 40, ''))) {
                return $wording;
            }
        }

        return $wordings[0];
    }

    /**
     * @param  list<string>  $suggestions
     * @return array{answer: AskAnswer, figures: null, business: null}
     */
    private function fixed(AskAnswerStatus $status, string $text, array $suggestions = []): array
    {
        return ['answer' => new AskAnswer($status, $text, suggestions: $suggestions), 'figures' => null, 'business' => null];
    }

    /** @return array{answer: AskAnswer, figures: null, business: null} */
    private function busy(): array
    {
        return $this->fixed(AskAnswerStatus::Busy, __('Kita is busy. Try again in a minute.'));
    }

    /**
     * @param  AskAnswer|array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}  $answer
     * @return array{answer: AskAnswer, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}
     */
    private function remember(string $key, AskAnswer|array $answer, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business): array
    {
        if (is_array($answer)) {
            ['answer' => $answer, 'figures' => $figures, 'business' => $business] = $answer;
        }

        $this->cache->put($key, $answer, $figures, $business);

        return ['answer' => $answer, 'figures' => $figures, 'business' => $business];
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
