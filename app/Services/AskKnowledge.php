<?php

namespace App\Services;

use App\Data\AskKnowledgeEntry;
use App\Queries\AskGeneratedKnowledgeQuery;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * Reads the Ask Kita knowledge from its single sources: the entry files in resources/content/ask, the Government
 * Finances Guide the Economy page already shows, and entries written from the database (finance lines, coverage,
 * Business Categories). Braced words are filled from config or the published finance years, so no limit or year is
 * copied into the text.
 */
final class AskKnowledge
{
    public function __construct(
        private readonly FinanceYears $financeYears,
        private readonly AskGeneratedKnowledgeQuery $generated,
    ) {}

    /**
     * Entries ready to index, and the ids left out with the reason.
     *
     * @return array{entries: list<AskKnowledgeEntry>, skipped: array<string, string>}
     */
    public function load(): array
    {
        return $this->build([...$this->fileEntries(), ...$this->guideEntries(), ...$this->generated->get()]);
    }

    /**
     * The glossary terms with the other names a question may use ("NTA", "National Tax Allotment", "IRA"), so a
     * question naming one also searches for the term and always has its definition in the context.
     *
     * @return list<array{entry: AskKnowledgeEntry, aliases: list<string>}>
     */
    public function glossary(): array
    {
        $path = resource_path(config('cagayan.ask.knowledge_path').'/glossary.json');

        if (! File::exists($path)) {
            return [];
        }

        $file = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
        $raws = array_values(array_map(fn (array $raw): array => $raw + ['topic' => $file['topic'] ?? 'glossary', 'section' => $file['section'] ?? 'Glossary'], $file['entries'] ?? []));
        $entries = collect($this->build($raws)['entries'])->keyBy('id');
        $terms = [];

        foreach ($raws as $raw) {
            $entry = $entries->get((string) ($raw['id'] ?? ''));

            if ($entry !== null) {
                $terms[] = ['entry' => $entry, 'aliases' => array_values(array_map('strval', [$entry->title, ...($raw['aliases'] ?? [])]))];
            }
        }

        return $terms;
    }

    /**
     * @param  list<array<string, mixed>>  $raws
     * @return array{entries: list<AskKnowledgeEntry>, skipped: array<string, string>}
     */
    private function build(array $raws): array
    {
        $entries = [];
        $skipped = [];
        $tokens = $this->tokens();

        foreach ($raws as $raw) {
            $id = (string) ($raw['id'] ?? '');
            $reason = $this->missing($raw);

            if ($reason !== null) {
                $skipped[$id === '' ? '(no id)' : $id] = $reason;

                continue;
            }

            if (isset($entries[$id])) {
                throw new RuntimeException("Duplicate Ask Kita entry id: {$id}");
            }

            $base = new AskKnowledgeEntry(
                id: $id,
                title: $this->fill((string) $raw['title'], $tokens, $id),
                text: $this->fill((string) $raw['text'], $tokens, $id),
                asks: array_values(array_map('strval', $raw['asks'] ?? [])),
                page: $raw['page'] ?? null,
                sourceUrl: $raw['source_url'] ?? null,
                topic: (string) ($raw['topic'] ?? 'using-kita'),
                section: isset($raw['section']) ? (string) $raw['section'] : null,
                aliases: array_values(array_map('strval', $raw['aliases'] ?? [])),
            );

            foreach ($this->chunk($base) as $chunk) {
                $entries[$chunk->id] = $chunk;
            }
        }

        return ['entries' => array_values($entries), 'skipped' => $skipped];
    }

    /**
     * Sentence-boundary contextual chunking: short entries stay whole; long entries split cleanly at sentence
     * boundaries with overlap so every chunk keeps its section, title and aliases in vector space.
     *
     * @return list<AskKnowledgeEntry>
     */
    private function chunk(AskKnowledgeEntry $entry): array
    {
        $max = max(250, (int) config('cagayan.ask.chunk_max_chars', 700));
        $overlap = max(0, (int) config('cagayan.ask.chunk_overlap_chars', 100));

        if (mb_strlen($entry->text) <= $max) {
            return [$entry];
        }

        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($entry->text)) ?: [$entry->text];
        $chunks = [];
        $current = '';

        foreach ($sentences as $sentence) {
            $sentence = trim($sentence);

            if ($sentence === '') {
                continue;
            }

            if ($current !== '' && mb_strlen($current) + 1 + mb_strlen($sentence) > $max) {
                $chunks[] = $current;
                $tail = $overlap > 0 ? trim(mb_substr($current, -$overlap)) : '';
                $current = $tail !== '' ? "{$tail} {$sentence}" : $sentence;
            } else {
                $current = $current === '' ? $sentence : "{$current} {$sentence}";
            }
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        if (count($chunks) <= 1) {
            return [$entry];
        }

        return array_map(fn (string $text, int $index): AskKnowledgeEntry => new AskKnowledgeEntry(
            id: "{$entry->id}#".($index + 1),
            title: $entry->title,
            text: $text,
            asks: $index === 0 ? $entry->asks : [],
            page: $entry->page,
            sourceUrl: $entry->sourceUrl,
            topic: $entry->topic,
            section: $entry->section,
            aliases: $entry->aliases,
        ), $chunks, array_keys($chunks));
    }

    /**
     * An entry about Kita names the public route it describes. An entry about anything outside Kita, such as a
     * permit, needs an official source checked by a team member (.claude/rules/content.md).
     *
     * @param  array<string, mixed>  $raw
     */
    private function missing(array $raw): ?string
    {
        foreach (['id', 'title', 'text'] as $field) {
            if (blank($raw[$field] ?? null)) {
                return "missing {$field}";
            }
        }

        if (filled($raw['page'] ?? null)) {
            return Route::has((string) $raw['page']) ? null : "unknown page route {$raw['page']}";
        }

        foreach (['source_url', 'verified_on', 'verified_by'] as $field) {
            if (blank($raw[$field] ?? null)) {
                return "no page and no {$field}";
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    private function fileEntries(): array
    {
        $entries = [];

        foreach (File::glob(resource_path(config('cagayan.ask.knowledge_path').'/*.json')) as $path) {
            $file = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);

            // A file names its topic and section once; an entry may name its own.
            foreach ($file['entries'] ?? [] as $entry) {
                $entries[] = $entry + array_filter(['topic' => $file['topic'] ?? null, 'section' => $file['section'] ?? null]);
            }
        }

        return $entries;
    }

    /**
     * The Government Finances Guide, read in place so the guide and the answers never drift apart.
     *
     * @return list<array<string, mixed>>
     */
    private function guideEntries(): array
    {
        $guide = json_decode(File::get(resource_path('content/analytics-guide.json')), true, flags: JSON_THROW_ON_ERROR);
        $page = 'public.economic-performance';
        $entries = [[
            'id' => 'guide-introduction',
            'title' => 'Government Finances Guide',
            'text' => $guide['introduction'],
            'page' => $page,
        ]];

        foreach ($guide['notes'] as $note) {
            $entries[] = ['id' => "guide-note-{$note['id']}", 'title' => $note['title'], 'text' => $note['text'], 'page' => $page];
        }

        foreach ($guide['budgetSteps'] as $step) {
            $entries[] = ['id' => "guide-budget-{$step['id']}", 'title' => $step['term'], 'text' => $step['text'], 'page' => $page];
        }

        $entries[] = [
            'id' => 'guide-not-available',
            'title' => 'Why a Figure Reads N/A',
            'text' => implode(' ', array_column($guide['reasons'], 'text')),
            'page' => $page,
        ];

        foreach ($guide['topics'] as $topic) {
            $entries[] = ['id' => "guide-topic-{$topic['id']}", 'title' => $topic['title'], 'text' => $topic['summary'], 'page' => $page];

            foreach ($topic['metrics'] as $metric) {
                $entries[] = [
                    'id' => 'guide-metric-'.str_replace('.', '-', $metric['id']),
                    'title' => $metric['label'],
                    'text' => trim("{$metric['meaning']} {$metric['why']} How it is worked out: {$metric['formula']}"),
                    'asks' => ["What is {$metric['label']}?", "What does {$metric['label']} mean?"],
                    'page' => $page,
                ];
            }
        }

        return array_map(fn (array $entry): array => $entry + ['topic' => 'finances', 'section' => 'Government Finances Guide'], $entries);
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        return [
            'finance_first_year' => (string) $this->financeYears->publishedFirstYear(),
            'finance_last_year' => (string) $this->financeYears->publishedLastYear(),
            'wish_cooldown_days' => (string) config('cagayan.wishes.cooldown_days'),
            'wish_edits' => (string) config('cagayan.wishes.edits_per_window'),
            'wish_edit_window_days' => (string) config('cagayan.wishes.edit_window_days'),
        ];
    }

    /** @param  array<string, string>  $tokens */
    private function fill(string $text, array $tokens, string $id): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', function (array $match) use ($tokens, $id): string {
            return $tokens[$match[1]] ?? throw new RuntimeException("Unknown token {{$match[1]}} in Ask Kita entry {$id}");
        }, $text);
    }
}
