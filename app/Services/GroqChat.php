<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Groq's OpenAI-compatible chat endpoint over plain Http, no package (D52), with a pre-flight token estimate. */
final class GroqChat
{
    public function configured(): bool
    {
        return filled(config('services.groq.key'));
    }

    /**
     * A conservative input token estimate, so an oversized prompt is caught before it spends a 413 call.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public function estimateTokens(array $messages): int
    {
        $bytes = strlen((string) json_encode($messages, JSON_UNESCAPED_UNICODE));

        return (int) ceil($bytes / 3.6);
    }

    /** @param  list<array<string, mixed>>  $messages */
    public function complete(array $messages, ?int $maxTokens = null, ?string $model = null): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Set GROQ_API_KEY in .env first.');
        }

        $payload = [
            'model' => $model ?: config('cagayan.ask.chat_model'),
            'messages' => $messages,
            'reasoning_effort' => config('cagayan.ask.reasoning_effort'),
            'include_reasoning' => false,
            'max_completion_tokens' => $maxTokens ?? (int) config('cagayan.ask.max_completion_tokens'),
            'temperature' => (float) config('cagayan.ask.temperature'),
        ];

        $response = Http::baseUrl(rtrim((string) config('services.groq.url'), '/'))
            ->withToken((string) config('services.groq.key'))
            ->acceptJson()
            ->timeout((int) config('cagayan.ask.timeout_seconds'))
            ->post('chat/completions', $payload)
            ->throw();

        // A reply stopped at max_completion_tokens ends mid-figure ("₱7."), so it reads as no reply and the caller falls
        // back to the verified figures.
        if ($response->json('choices.0.finish_reason') === 'length') {
            Log::info('Ask Kita model reply hit the completion limit', ['model' => $payload['model'], 'usage' => $response->json('usage')]);

            return '';
        }

        $content = $response->json('choices.0.message.content');

        return is_string($content) ? trim($content) : '';
    }
}
