<?php

namespace App\Console\Commands;

use App\Actions\AnswerQuestion;
use App\Data\AskKnowledgeEntry;
use App\Services\AskKnowledge;
use App\Services\UpstashVector;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * The knowledge files are the source of truth and Upstash holds a copy (plan 26-12-06). Only changed entries are
 * sent, entries that no longer exist are removed, so a second run with no edits changes nothing.
 */
#[Signature('ask:index')]
#[Description('Copy the Ask Kita knowledge entries into this environment\'s Upstash namespace')]
final class IndexAskKnowledgeCommand extends Command
{
    public function handle(AskKnowledge $knowledge, UpstashVector $vector): int
    {
        if (! $vector->configured()) {
            $this->error('Set UPSTASH_VECTOR_REST_URL and UPSTASH_VECTOR_REST_TOKEN in .env first.');

            return self::FAILURE;
        }

        $namespace = (string) config('cagayan.ask.namespace');
        ['entries' => $entries, 'skipped' => $skipped] = $knowledge->load();

        foreach ($skipped as $id => $reason) {
            $this->warn("Skipped {$id}: {$reason}");
        }

        $stored = $vector->storedHashes($namespace);
        $changed = array_values(array_filter(
            $entries,
            fn (AskKnowledgeEntry $entry): bool => ($stored[$entry->id] ?? null) !== $entry->hash(),
        ));
        $stale = array_values(array_diff(array_keys($stored), array_map(fn (AskKnowledgeEntry $entry): string => $entry->id, $entries)));

        foreach (array_chunk($changed, max(1, (int) config('cagayan.ask.upsert_batch'))) as $batch) {
            $vector->upsert($namespace, array_map(fn (AskKnowledgeEntry $entry): array => [
                'id' => $entry->id,
                'data' => $entry->embeddedText(),
                'metadata' => $entry->metadata(),
            ], $batch));
        }

        $vector->delete($namespace, $stale);

        if ($changed !== [] || $stale !== []) {
            AnswerQuestion::forgetCachedAnswers();
        }

        $this->info(sprintf(
            'Namespace %s: %d indexed, %d unchanged, %d removed, %d skipped.',
            $namespace,
            count($changed),
            count($entries) - count($changed),
            count($stale),
            count($skipped),
        ));

        return self::SUCCESS;
    }
}
