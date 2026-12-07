<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Groq's OpenAI-compatible chat endpoint over plain Http, no package (D52). The model comes from config, so moving
 * between gpt-oss-120b and gpt-oss-20b is a .env change. Failures throw, and the caller decides what the visitor sees.
 */
final class GroqChat
{
    public function configured(): bool
    {
        return filled(config('services.groq.key'));
    }

    /**
     * @param  list<array{role: string, content: string}>  $messages
     */
    public function complete(array $messages, ?int $maxTokens = null): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Set GROQ_API_KEY in .env first.');
        }

        $response = Http::baseUrl(rtrim((string) config('services.groq.url'), '/'))
            ->withToken((string) config('services.groq.key'))
            ->acceptJson()
            ->timeout((int) config('cagayan.ask.timeout_seconds'))
            ->post('chat/completions', [
                'model' => config('cagayan.ask.chat_model'),
                'messages' => $messages,
                'reasoning_effort' => config('cagayan.ask.reasoning_effort'),
                'include_reasoning' => false,
                'max_completion_tokens' => $maxTokens ?? (int) config('cagayan.ask.max_completion_tokens'),
                'temperature' => (float) config('cagayan.ask.temperature'),
            ])
            ->throw();

        return trim((string) $response->json('choices.0.message.content'));
    }
}
