<?php

namespace App\Services;

use App\Data\GroqReply;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Groq's OpenAI-compatible chat endpoint over plain Http, no package (D52). Supports single-call completions,
 * optional model override (e.g. gpt-oss-20b primary with gpt-oss-120b fallback/expound), pre-flight token estimation,
 * and optional tool calling.
 */
final class GroqChat
{
    public function configured(): bool
    {
        return filled(config('services.groq.key'));
    }

    /**
     * Conservative input token estimate (~3.6 chars/token) so oversized payloads are caught before spending a 413 call.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public function estimateTokens(array $messages): int
    {
        $bytes = strlen((string) json_encode($messages, JSON_UNESCAPED_UNICODE));

        return (int) ceil($bytes / 3.6);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    public function complete(array $messages, ?int $maxTokens = null, ?string $model = null): string
    {
        return trim((string) ($this->request($messages, null, $maxTokens, $model)->content ?? ''));
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>  $tools
     */
    public function completeWithTools(array $messages, array $tools, ?int $maxTokens = null, ?string $model = null): GroqReply
    {
        return $this->request($messages, $tools, $maxTokens, $model);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  list<array<string, mixed>>|null  $tools
     */
    private function request(array $messages, ?array $tools, ?int $maxTokens, ?string $model): GroqReply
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

        if ($tools !== null && $tools !== []) {
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $response = Http::baseUrl(rtrim((string) config('services.groq.url'), '/'))
            ->withToken((string) config('services.groq.key'))
            ->acceptJson()
            ->timeout((int) config('cagayan.ask.timeout_seconds'))
            ->post('chat/completions', $payload)
            ->throw();

        $message = $response->json('choices.0.message');

        if (! is_array($message)) {
            return new GroqReply(null);
        }

        $content = isset($message['content']) && is_string($message['content']) ? trim($message['content']) : null;

        // A reply stopped at max_completion_tokens ends mid-figure ("₱7."), so it reads as no reply and the caller falls
        // back to the verified figures (owner report, 26-12-09).
        if ($response->json('choices.0.finish_reason') === 'length') {
            Log::info('Ask Kita model reply hit the completion limit', ['model' => $payload['model'], 'usage' => $response->json('usage')]);
            $content = null;
        }

        $calls = [];

        foreach ((array) ($message['tool_calls'] ?? []) as $call) {
            if (! is_array($call)) {
                continue;
            }

            $name = (string) ($call['function']['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $rawArgs = $call['function']['arguments'] ?? '{}';
            $decoded = is_string($rawArgs) ? json_decode($rawArgs, true) : $rawArgs;

            $calls[] = [
                'id' => (string) ($call['id'] ?? 'call_'.count($calls)),
                'name' => $name,
                'arguments' => is_array($decoded) ? $decoded : [],
            ];
        }

        return new GroqReply(
            content: $content === '' ? null : $content,
            toolCalls: $calls,
            rawMessage: $calls === [] ? null : $message,
        );
    }
}
