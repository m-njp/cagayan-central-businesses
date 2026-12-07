<?php

namespace App\Services;

use App\Data\AskKnowledgeEntry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Retrieves public Ask Kita knowledge entries from Upstash Vector (derived index) blended with deterministic local
 * glossary and acronym-preserving lexical matching so multi-part questions and domain acronyms (COA, NTA, LGU, BIR,
 * DTI, SEC, GDP) never get dropped.
 */
final class AskRetriever
{
    private const array STOP_WORDS = [
        'what', 'which', 'where', 'when', 'does', 'doing', 'about', 'with', 'from', 'this', 'that', 'there', 'have',
        'much', 'many', 'paano', 'saan', 'kailan', 'yung', 'into', 'your', 'some', 'more', 'most', 'very',
    ];

    /** Domain acronyms of 2 to 3 characters that must never be dropped by lexical matching. */
    private const array KEEP_SHORT = [
        'coa', 'nta', 'ira', 'lgu', 'bir', 'dti', 'sec', 'gdp', 'psa', 'aar', 'fy', 'net', 'tax', 'owe', 'top',
    ];

    public function __construct(
        private readonly UpstashVector $vector,
        private readonly AskKnowledge $knowledge,
        private readonly AskAnswerCache $answers,
    ) {}

    /**
     * Retrieves the closest knowledge entries for a query, optionally boosted by a previous turn and glossary aliases.
     *
     * @param  list<array{entry: AskKnowledgeEntry, aliases: list<string>}>  $terms
     * @return list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}>
     */
    public function retrieve(string $query, ?string $previousQuestion = null, array $terms = [], bool $prependTerms = true): array
    {
        $aliases = $terms === [] ? [] : array_merge(...array_map(fn (array $term): array => $term['aliases'], $terms));
        $search = trim(implode(' ', [$previousQuestion ?? '', $query, ...$aliases]));
        $found = $this->search($search, $query);

        // Blend top local lexical hits when Upstash returns few matches so exact title/acronym questions stay accurate.
        $topK = (int) config('cagayan.ask.top_k');

        if (count($found) < $topK) {
            $seen = array_flip(array_column($found, 'title'));

            foreach ($this->wordMatches($query, 3) as $lexical) {
                if (! isset($seen[$lexical['title']])) {
                    $found[] = $lexical;
                    $seen[$lexical['title']] = true;
                }

                if (count($found) >= $topK) {
                    break;
                }
            }
        }

        foreach ($prependTerms ? $terms : [] as $term) {
            if (! in_array($term['entry']->title, array_column($found, 'title'), true)) {
                array_unshift($found, $this->row($term['entry']));
            }
        }

        return array_slice($found, 0, $topK);
    }

    /**
     * Glossary entries matching the given entry titles.
     *
     * @param  list<string>  $titles
     * @return list<array{entry: AskKnowledgeEntry, aliases: list<string>}>
     */
    public function glossaryByTitles(array $titles): array
    {
        if ($titles === []) {
            return [];
        }

        return array_values(array_filter(
            once(fn (): array => $this->knowledge->glossary()),
            fn (array $term): bool => in_array($term['entry']->title, $titles, true),
        ));
    }

    /** @return list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}> */
    public function wordMatches(string $question, ?int $limit = null): array
    {
        $tokens = array_values(array_unique(array_diff(
            array_filter(
                explode(' ', $this->plain($question)),
                // A bare year matches every finance entry, so it never counts as a knowledge word.
                fn (string $word): bool => ! ctype_digit($word) && (strlen($word) > 3 || in_array($word, self::KEEP_SHORT, true)),
            ),
            self::STOP_WORDS,
        )));

        if ($tokens === []) {
            return [];
        }

        $scored = collect($this->knowledge->load()['entries'])
            ->map(function (AskKnowledgeEntry $entry) use ($tokens): array {
                $title = ' '.$this->plain($entry->title).' ';
                $body = ' '.$this->plain($entry->embeddedText()).' ';
                $score = 0;

                foreach ($tokens as $word) {
                    if (str_contains($title, " {$word} ")) {
                        $score += 3;
                    } elseif (str_contains($body, " {$word} ")) {
                        $score += 1;
                    }
                }

                return ['entry' => $entry, 'score' => $score];
            })
            ->filter(fn (array $match): bool => $match['score'] > 0)
            ->sortByDesc('score')
            ->take($limit ?? (int) config('cagayan.ask.top_k'));

        return array_values($scored->map(fn (array $match): array => $this->row($match['entry']))->all());
    }

    /** @return list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}> */
    private function search(string $search, string $question): array
    {
        if (! $this->vector->configured()) {
            return $this->wordMatches($question);
        }

        $key = 'ask:search:'.$this->answers->version().':'.hash('sha256', (string) config('cagayan.ask.namespace').'|'.Str::lower($this->plain($search)));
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
        $found = $this->found(array_map(
            fn (array $match): array => (array) $match['metadata'],
            array_filter($matches, fn (array $match): bool => $match['score'] >= $floor),
        ));
        Cache::put($key, $found, now()->addMinutes((int) config('cagayan.ask.search_cache_minutes')));

        return $found;
    }

    /**
     * @param  array<mixed>  $rows
     * @return list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}>
     */
    private function found(array $rows): array
    {
        return array_values(array_map(fn (mixed $row): array => [
            'title' => (string) ($row['title'] ?? ''),
            'text' => (string) ($row['text'] ?? ''),
            'page' => isset($row['page']) ? (string) $row['page'] : null,
            'source_url' => isset($row['source_url']) ? (string) $row['source_url'] : null,
            'topic' => (string) ($row['topic'] ?? 'using-kita'),
        ], array_filter($rows, is_array(...))));
    }

    /** @return array{title: string, text: string, page: ?string, source_url: ?string, topic: string} */
    private function row(AskKnowledgeEntry $entry): array
    {
        return [
            'title' => $entry->title,
            'text' => $entry->text,
            'page' => $entry->page,
            'source_url' => $entry->sourceUrl,
            'topic' => $entry->topic,
        ];
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }
}
