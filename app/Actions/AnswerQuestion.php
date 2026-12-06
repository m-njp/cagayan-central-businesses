<?php

namespace App\Actions;

use App\Data\AskAnswer;
use App\Data\AskFigureRow;
use App\Data\AskFigureSpan;
use App\Data\AskFinanceContext;
use App\Data\AskKnowledgeEntry;
use App\Data\AskSource;
use App\Enums\AskAnswerStatus;
use App\Queries\AskFinanceContextQuery;
use App\Services\AskDailyCap;
use App\Services\AskFigureIntent;
use App\Services\AskKnowledge;
use App\Services\GroqChat;
use App\Services\SpokenAnswers;
use App\Services\UpstashVector;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Answers one Ask Kita question (plan 26-12-06) with at most one model call. Fixed replies cost nothing: the off
 * switch, refused questions, cached answers and questions Kita has nothing on. Otherwise the closest knowledge
 * entries and the verified figures the question names go to Groq, and an answer quoting a number that is not in
 * that context is replaced by the plain figures (metrics.md M26: the model describes, SQL computes).
 */
final class AnswerQuestion
{
    private const string VERSION_KEY = 'ask:version';

    private const array STOP_WORDS = ['what', 'which', 'where', 'when', 'does', 'doing', 'about', 'with', 'from', 'this', 'that', 'there', 'have', 'much', 'many', 'paano', 'saan', 'kailan', 'yung'];

    public function __construct(
        private readonly UpstashVector $vector,
        private readonly AskKnowledge $knowledge,
        private readonly AskFigureIntent $intent,
        private readonly AskFinanceContextQuery $finance,
        private readonly GroqChat $chat,
        private readonly AskDailyCap $dailyCap,
        private readonly SpokenAnswers $spoken,
    ) {}

    /** Called when figures are republished or the knowledge is reindexed, so no cached answer outlives its facts. */
    public static function forgetCachedAnswers(): void
    {
        Cache::forever(self::VERSION_KEY, Str::random(12));
    }

    /**
     * Busy and off replies are read by the browser voice: they spend nothing and say Kita cannot answer right now. A
     * spoken question (Talk With Kita) asks for a two-sentence answer, which is written and voiced faster.
     *
     * @param  list<array{question: string, answer: string}>  $history
     */
    public function handle(string $question, array $history = [], bool $spoken = false): AskAnswer
    {
        $answer = $this->answer($question, $history, $spoken);

        if (in_array($answer->status, [AskAnswerStatus::Busy, AskAnswerStatus::Off], true)) {
            return $answer;
        }

        return new AskAnswer($answer->status, $answer->text, $answer->sources, $this->spoken->register($answer->text));
    }

    /**
     * @param  list<array{question: string, answer: string}>  $history
     */
    private function answer(string $question, array $history, bool $spoken): AskAnswer
    {
        if (! config('cagayan.ask.enabled')) {
            return new AskAnswer(AskAnswerStatus::Off, __('Ask Kita is off right now. Try again later.'));
        }

        foreach (config('cagayan.ask.refuse_patterns') as $reason => $pattern) {
            if (preg_match($pattern, $question) === 1) {
                return new AskAnswer(AskAnswerStatus::Refused, $reason === 'private'
                    ? __('Kita never shares a single business\'s sales, owner or contact details. You can ask about a town\'s government finances or how to use Kita.')
                    : __('I can only answer questions about Kita, Cagayan\'s government finances and starting a business.'));
            }
        }

        $cacheKey = 'ask:answer:'.Cache::get(self::VERSION_KEY, '0').':'.hash('sha256', json_encode([Str::lower($question), $history, $spoken], JSON_THROW_ON_ERROR));
        $cached = Cache::get($cacheKey);

        if (is_array($cached)) {
            return $this->fromCache($cached);
        }

        $entries = $this->entries($question);
        $figures = $this->figures($question, $history);

        if ($entries === [] && $figures === null) {
            return $this->remember($cacheKey, new AskAnswer(AskAnswerStatus::NotFound, __('I do not have that in Kita yet. You can ask about a town\'s government finances, what a figure means, or how to use a page.')));
        }

        if (! $this->dailyCap->take()) {
            return $this->busy();
        }

        $context = $this->context($entries, $figures);

        try {
            [$text, $used] = $this->cited($this->chat->complete($this->messages($context, $question, $history, $spoken)));
            $text = $this->clean($text);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 429) {
                return $this->busy();
            }

            Log::warning('Ask Kita model call failed', ['status' => $exception->response->status()]);

            return $this->factsAnswer($entries, $figures);
        } catch (Throwable $exception) {
            Log::warning('Ask Kita model call failed', ['error' => class_basename($exception)]);

            return $this->factsAnswer($entries, $figures);
        }

        if ($text === '' || ! $this->quotesOnly($text, $context.' '.$question.' '.json_encode($history))) {
            return $this->remember($cacheKey, $this->factsAnswer($entries, $figures));
        }

        $usedEntries = $used === null ? $entries : array_values(array_filter($entries, fn (array $entry): bool => in_array($entry['title'], $used, true)));

        return $this->remember($cacheKey, new AskAnswer(AskAnswerStatus::Answered, $text, $this->sources($usedEntries, $figures, $text)));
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
        $pattern = '/\s*\bUSED:\s*((?:\[[^\]\n]*\]\s*)+|none\b\.?)/i';

        if (preg_match_all($pattern, $reply, $matches) === 0) {
            return [$reply, null];
        }

        preg_match_all('/\[([^\]\n]+)\]/', implode(' ', $matches[1]), $titles);

        return [trim((string) preg_replace($pattern, '', $reply)), array_map('trim', $titles[1])];
    }

    /**
     * The closest knowledge entries from Upstash, or a plain word match over the same entries when Upstash is not
     * set up or does not answer.
     *
     * @return list<array{title: string, text: string, page: ?string, source_url: ?string}>
     */
    private function entries(string $question): array
    {
        if ($this->vector->configured()) {
            try {
                $matches = $this->vector->query((string) config('cagayan.ask.namespace'), $question, (int) config('cagayan.ask.top_k'));
                $floor = max((float) config('cagayan.ask.similarity_min'), ($matches[0]['score'] ?? 0.0) - (float) config('cagayan.ask.similarity_window'));
                $close = array_filter($matches, fn (array $match): bool => $match['score'] >= $floor);

                return array_values(array_map(fn (array $match): array => [
                    'title' => (string) ($match['metadata']['title'] ?? ''),
                    'text' => (string) ($match['metadata']['text'] ?? ''),
                    'page' => $match['metadata']['page'] ?? null,
                    'source_url' => $match['metadata']['source_url'] ?? null,
                ], $close));
            } catch (Throwable $exception) {
                Log::warning('Ask Kita search fell back to word matching', ['error' => class_basename($exception)]);
            }
        }

        return $this->wordMatches($question);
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

        return array_values($scored->map(fn (array $match): array => [
            'title' => $match['entry']->title,
            'text' => $match['entry']->text,
            'page' => $match['entry']->page,
            'source_url' => $match['entry']->sourceUrl,
        ])->all());
    }

    /**
     * A follow-up such as "What about 2025?" reads the town and line from the previous question.
     *
     * @param  list<array{question: string, answer: string}>  $history
     */
    private function figures(string $question, array $history): ?AskFinanceContext
    {
        $read = $this->intent->read($question);

        if ($read === null && $history !== [] && $this->intent->continues($question)) {
            $read = $this->intent->read($history[array_key_last($history)]['question'].' '.$question);
        }

        return $read === null ? null : $this->finance->get($read);
    }

    /** @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries */
    private function context(array $entries, ?AskFinanceContext $figures): string
    {
        $sections = [];

        if ($entries !== []) {
            $sections[] = "KITA KNOWLEDGE\n".implode("\n", array_map(fn (array $entry): string => "[{$entry['title']}] {$entry['text']}", $entries));
        }

        if ($figures !== null) {
            $sections[] = "VERIFIED GOVERNMENT FIGURES (COA audit reports, Philippine pesos)\n".implode("\n", $this->figureLines($figures));

            if ($figures->notAvailable !== []) {
                $sections[] = "NOT AVAILABLE (no verified figure)\n".implode('; ', $figures->notAvailable);
            }
        }

        return implode("\n\n", $sections);
    }

    /** @return list<string> */
    private function figureLines(AskFinanceContext $figures): array
    {
        $lines = array_map(fn (AskFigureSpan $span): string => "- {$span->town}, {$span->line}, FY{$span->fromYear} to FY{$span->toYear}: from {$this->amount($span->fromValue)} to {$this->amount($span->toValue)}, {$this->movement($span->change, $span->percentChange)}", $figures->spans);

        $totals = collect($figures->rows)->whereNotNull('reportingTowns')->keyBy(fn (AskFigureRow $row): string => "{$row->line}|{$row->fiscalYear}");

        foreach ($figures->rows as $row) {
            $lines[] = '- '.$this->rowLine($row, $row->reportingTowns === null ? $totals->get("{$row->line}|{$row->fiscalYear}") : null);
        }

        return $lines === [] ? ['- None published for these years.'] : $lines;
    }

    /** A town's decrease carries the Sum of Reporting Towns change for the same year, so the answer can compare. */
    private function rowLine(AskFigureRow $row, ?AskFigureRow $total): string
    {
        $town = $row->reportingTowns === null ? $row->town : "{$row->town} ({$row->reportingTowns} of {$row->totalTowns} towns reporting)";
        $line = "{$town}, {$row->line}, FY{$row->fiscalYear}: {$this->amount($row->value)}";

        if ($row->change !== null && $row->comparable) {
            $line .= ', '.$this->movement($row->change, $row->percentChange).' from FY'.($row->fiscalYear - 1);

            if ($total?->change !== null && $total->comparable && bccomp($this->decimal($row->change), '0', 2) < 0) {
                $line .= ", while the Sum of Reporting Towns {$row->line} was {$this->movement($total->change, $total->percentChange)} that year";
            }
        } elseif ($row->change !== null) {
            $line .= ', not comparable with FY'.($row->fiscalYear - 1);
        }

        if ($row->rank !== null) {
            $line .= ", rank {$row->rank} of {$row->rankedOf} reporting towns by Income";
        }

        return $row->restatedIn === null ? $line : "{$line} (restated in the FY{$row->restatedIn} report)";
    }

    private function movement(string $change, ?string $percent): string
    {
        $direction = match (bccomp($this->decimal($change), '0', 2)) {
            1 => 'up',
            -1 => 'down',
            default => 'unchanged',
        };

        if ($direction === 'unchanged') {
            return $direction;
        }

        return "{$direction} {$this->short(ltrim($change, '-'))}".($percent === null ? '' : ' ('.ltrim($percent, '-').'%)');
    }

    /** Both forms, so the model can quote the short one and the number check finds either. */
    private function amount(string $value): string
    {
        return "{$this->short($value)} ({$this->full($value)})";
    }

    private function full(string $value): string
    {
        $sign = str_starts_with($value, '-') ? '-' : '';
        [$whole, $cents] = array_pad(explode('.', ltrim($value, '-')), 2, '00');

        return $sign.'₱'.strrev(implode(',', str_split(strrev($whole), 3))).'.'.str_pad(substr($cents, 0, 2), 2, '0');
    }

    /** ₱1.33B for 1,328,465,373.12, rounded half up like the Economy page. */
    private function short(string $value): string
    {
        $sign = str_starts_with($value, '-') ? '-' : '';
        $size = $this->decimal(ltrim($value, '-'));

        foreach (['1000000000' => 'B', '1000000' => 'M', '1000' => 'K'] as $unit => $suffix) {
            if (bccomp($size, (string) $unit, 2) >= 0) {
                return $sign.'₱'.bcadd(bcdiv($size, (string) $unit, 3), '0.005', 2).$suffix;
            }
        }

        return $this->full($value);
    }

    /** @return numeric-string */
    private function decimal(string $value): string
    {
        if (! is_numeric($value)) {
            throw new InvalidArgumentException('Finance figures must be decimal strings.');
        }

        return $value;
    }

    /**
     * @param  list<array{question: string, answer: string}>  $history
     * @return list<array{role: string, content: string}>
     */
    private function messages(string $context, string $question, array $history, bool $spoken): array
    {
        $instructions = trim(File::get(resource_path(config('cagayan.ask.knowledge_path').'/instructions.txt')));

        if ($spoken) {
            $instructions .= "\n\n".trim(File::get(resource_path(config('cagayan.ask.knowledge_path').'/spoken.txt')));
        }

        $messages = [['role' => 'system', 'content' => "{$instructions}\n\nCONTEXT\n{$context}"]];

        foreach (array_slice($history, -(int) config('cagayan.ask.history_turns')) as $turn) {
            $messages[] = ['role' => 'user', 'content' => $turn['question']];
            $messages[] = ['role' => 'assistant', 'content' => $turn['answer']];
        }

        $messages[] = ['role' => 'user', 'content' => $question];

        return $messages;
    }

    /** Every number in the answer must appear in what the model was given; small counts such as "two" written as 2 pass. */
    private function quotesOnly(string $answer, string $given): bool
    {
        $allowed = array_flip($this->numbers($given));

        foreach ($this->numbers($answer) as $number) {
            if (! isset($allowed[$number]) && ! (ctype_digit($number) && (int) $number <= 10)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function numbers(string $text): array
    {
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $matches);

        return array_map(fn (string $number): string => str_replace(',', '', $number), $matches[0]);
    }

    /**
     * Used when the model is unavailable or quoted a number it was not given.
     *
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries
     */
    private function plainFacts(array $entries, ?AskFinanceContext $figures): string
    {
        if ($figures !== null && ($figures->rows !== [] || $figures->spans !== [])) {
            return __('These are the verified government figures Kita has for your question:')."\n".implode("\n", $this->figureLines($figures));
        }

        return $entries[0]['text'] ?? __('I do not have that in Kita yet.');
    }

    /** @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries */
    private function factsAnswer(array $entries, ?AskFinanceContext $figures): AskAnswer
    {
        $text = $this->plainFacts($entries, $figures);
        // The plain facts are the figures when there are any, otherwise the closest entry's text.
        $usedEntries = $figures !== null && ($figures->rows !== [] || $figures->spans !== []) ? [] : array_slice($entries, 0, 1);

        return new AskAnswer(AskAnswerStatus::Answered, $text, $this->sources($usedEntries, $figures, $text));
    }

    /**
     * One link per knowledge entry the answer used, then the COA report behind each figure the answer quotes: a row counts
     * when the answer repeats its amount, or names its town and its fiscal year.
     *
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string}>  $entries
     * @return list<AskSource>
     */
    private function sources(array $entries, ?AskFinanceContext $figures, string $answer): array
    {
        $quoted = array_flip($this->numbers($answer));
        $plainAnswer = ' '.Str::lower(Str::ascii($answer)).' ';

        $sources = [];

        foreach ($entries as $entry) {
            $url = $entry['source_url'] ?? ($entry['page'] === null ? null : route($entry['page'], absolute: false));
            $sources[$url ?? ''] ??= $url === null ? null : new AskSource($entry['title'], $url);
        }

        $reports = [];

        foreach ($figures === null ? [] : $figures->rows as $row) {
            if ($row->sourceUrl !== null && ! isset($reports["{$row->town}|{$row->fiscalYear}"]) && $this->quotes($row, $quoted, $plainAnswer)) {
                $reports["{$row->town}|{$row->fiscalYear}"] = true;
                $sources[$row->sourceUrl] = new AskSource("{$row->town} FY{$row->fiscalYear} COA Report", $row->sourceUrl);
            }
        }

        return array_slice(array_values(array_filter($sources)), 0, (int) config('cagayan.ask.sources_max'));
    }

    /** @param  array<string, int>  $quoted */
    private function quotes(AskFigureRow $row, array $quoted, string $plainAnswer): bool
    {
        foreach ([...$this->numbers($this->short($row->value)), ...$this->numbers($this->full($row->value))] as $number) {
            if (isset($quoted[$number])) {
                return true;
            }
        }

        $town = Str::lower(Str::ascii((string) preg_replace('/ City$/', '', $row->town)));

        return str_contains($plainAnswer, $town) && str_contains($plainAnswer, (string) $row->fiscalYear);
    }

    /** Plain text for the box (design.md): no markdown emphasis, em or en dashes, exclamation marks, or "FY2014-2025". */
    private function clean(string $text): string
    {
        $text = str_replace(['**', '__', '—', '–'], ['', '', ', ', '-'], $text);
        $text = (string) preg_replace('/(FY)?((?:19|20)\d\d)\s*-\s*(FY)?((?:19|20)\d\d)/', '$1$2 to $1$4', $text);

        return trim((string) preg_replace('/!+/', '.', $text));
    }

    private function busy(): AskAnswer
    {
        return new AskAnswer(AskAnswerStatus::Busy, __('Kita is busy. Try again in a minute.'));
    }

    private function remember(string $key, AskAnswer $answer): AskAnswer
    {
        Cache::put($key, [
            'status' => $answer->status->value,
            'text' => $answer->text,
            'sources' => array_map(fn (AskSource $source): array => [$source->title, $source->url], $answer->sources),
        ], now()->addMinutes((int) config('cagayan.ask.cache_minutes')));

        return $answer;
    }

    /** @param  array<string, mixed>  $cached */
    private function fromCache(array $cached): AskAnswer
    {
        return new AskAnswer(
            AskAnswerStatus::from((string) $cached['status']),
            (string) $cached['text'],
            array_values(array_map(fn (array $source): AskSource => new AskSource((string) $source[0], (string) $source[1]), (array) $cached['sources'])),
        );
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
