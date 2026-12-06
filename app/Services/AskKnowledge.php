<?php

namespace App\Services;

use App\Data\AskKnowledgeEntry;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use RuntimeException;

/**
 * Reads the Ask Kita knowledge from its single sources: the entry files in resources/content/ask and the Government
 * Finances Guide the Economy page already shows. Braced words are filled from config or the published finance
 * years, so no limit or year is copied into the text.
 */
final class AskKnowledge
{
    public function __construct(private readonly FinanceYears $financeYears) {}

    /**
     * Entries ready to index, and the ids left out with the reason.
     *
     * @return array{entries: list<AskKnowledgeEntry>, skipped: array<string, string>}
     */
    public function load(): array
    {
        $entries = [];
        $skipped = [];
        $tokens = $this->tokens();

        foreach ([...$this->fileEntries(), ...$this->guideEntries()] as $raw) {
            $id = (string) ($raw['id'] ?? '');
            $reason = $this->missing($raw);

            if ($reason !== null) {
                $skipped[$id === '' ? '(no id)' : $id] = $reason;

                continue;
            }

            if (isset($entries[$id])) {
                throw new RuntimeException("Duplicate Ask Kita entry id: {$id}");
            }

            $entries[$id] = new AskKnowledgeEntry(
                id: $id,
                title: $this->fill((string) $raw['title'], $tokens, $id),
                text: $this->fill((string) $raw['text'], $tokens, $id),
                asks: array_values(array_map('strval', $raw['asks'] ?? [])),
                page: $raw['page'] ?? null,
                sourceUrl: $raw['source_url'] ?? null,
            );
        }

        return ['entries' => array_values($entries), 'skipped' => $skipped];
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

            foreach ($file['entries'] ?? [] as $entry) {
                $entries[] = $entry;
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

        return $entries;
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
