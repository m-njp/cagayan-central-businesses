<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Upstash Vector over its REST API, no package (D52). The index was created with a hosted embedding model, so
 * Upstash embeds the `data` text itself on upsert and on query. Only public knowledge text is ever sent.
 */
final class UpstashVector
{
    public function configured(): bool
    {
        return filled(config('services.upstash_vector.url')) && filled(config('services.upstash_vector.token'));
    }

    /**
     * @param  list<array{id: string, data: string, metadata: array<string, mixed>}>  $items
     */
    public function upsert(string $namespace, array $items): void
    {
        if ($items !== []) {
            $this->client()->post('upsert-data/'.rawurlencode($namespace), $items)->throw();
        }
    }

    /**
     * Every stored id with the content hash kept in its metadata, read page by page.
     *
     * @return array<string, ?string>
     */
    public function storedHashes(string $namespace): array
    {
        $hashes = [];
        $cursor = '0';

        do {
            $result = $this->client()->post('range/'.rawurlencode($namespace), [
                'cursor' => $cursor,
                'limit' => (int) config('cagayan.ask.range_page'),
                'includeMetadata' => true,
            ])->throw()->json('result');

            foreach ($result['vectors'] ?? [] as $vector) {
                $hashes[(string) $vector['id']] = $vector['metadata']['hash'] ?? null;
            }

            $cursor = (string) ($result['nextCursor'] ?? '');
        } while ($cursor !== '');

        return $hashes;
    }

    /**
     * @param  list<string>  $ids
     */
    public function delete(string $namespace, array $ids): void
    {
        if ($ids !== []) {
            $this->client()->delete('delete/'.rawurlencode($namespace), ['ids' => $ids])->throw();
        }
    }

    /** Empties one namespace, so the next upsert starts from nothing (ask:index --fresh). */
    public function reset(string $namespace): void
    {
        $this->client()->delete('reset/'.rawurlencode($namespace))->throw();
    }

    /**
     * The closest entries to the question, best first.
     *
     * @return list<array{id: string, score: float, metadata: array<string, mixed>}>
     */
    public function query(string $namespace, string $question, int $topK): array
    {
        $results = $this->client()->post('query-data/'.rawurlencode($namespace), [
            'data' => $question,
            'topK' => $topK,
            'includeMetadata' => true,
        ])->throw()->json('result') ?? [];

        return array_values(array_map(fn (array $result): array => [
            'id' => (string) $result['id'],
            'score' => (float) $result['score'],
            'metadata' => $result['metadata'] ?? [],
        ], $results));
    }

    private function client(): PendingRequest
    {
        if (! $this->configured()) {
            throw new RuntimeException('Set UPSTASH_VECTOR_REST_URL and UPSTASH_VECTOR_REST_TOKEN in .env first.');
        }

        return Http::baseUrl(rtrim((string) config('services.upstash_vector.url'), '/'))
            ->withToken((string) config('services.upstash_vector.token'))
            ->acceptJson()
            ->timeout((int) config('cagayan.ask.timeout_seconds'));
    }
}
