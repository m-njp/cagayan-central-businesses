<?php

namespace App\Services;

use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

/**
 * The conversation an answer remembers, sealed by the server: the last turns' questions, a short digest of each answer
 * and what each asked for. The browser keeps the token and sends it back with the next question; it cannot read or
 * change it, and nothing is stored on the server (privacy-rules.md, P16). A token that fails to open, or is older than
 * thread_minutes, starts a new conversation.
 */
final class AskThread
{
    /**
     * @return list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>
     */
    public function open(?string $token): array
    {
        if ($token === null || $token === '') {
            return [];
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            return [];
        }

        if (! is_array($payload) || ($payload['at'] ?? 0) < now()->subMinutes((int) config('cagayan.ask.thread_minutes'))->getTimestamp()) {
            return [];
        }

        return array_values(array_map(fn (array $turn): array => [
            'question' => (string) $turn['question'],
            'digest' => (string) $turn['digest'],
            'figures' => is_array($turn['figures'] ?? null) ? new AskFigureQuestion(...$turn['figures']) : null,
            'business' => is_array($turn['business'] ?? null) ? new AskBusinessQuestion(...$turn['business']) : null,
        ], (array) ($payload['turns'] ?? [])));
    }

    /**
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     */
    public function seal(array $turns, string $question, string $answer, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business): string
    {
        $turns[] = ['question' => $question, 'digest' => $this->digest($answer), 'figures' => $figures, 'business' => $business];

        return Crypt::encryptString(json_encode([
            'at' => now()->getTimestamp(),
            'turns' => array_map(fn (array $turn): array => [
                'question' => $turn['question'],
                'digest' => $turn['digest'],
                'figures' => $turn['figures'] === null ? null : get_object_vars($turn['figures']),
                'business' => $turn['business'] === null ? null : get_object_vars($turn['business']),
            ], array_slice($turns, -(int) config('cagayan.ask.history_turns'))),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * What the cache key needs from a thread: the same question after a different conversation is a different answer.
     *
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion}>  $turns
     */
    public function signature(array $turns): string
    {
        return $turns === [] ? 'new' : hash('sha256', json_encode(array_map(fn (array $turn): array => [
            $turn['question'], $turn['digest'], $turn['figures'] === null ? null : get_object_vars($turn['figures']),
            $turn['business'] === null ? null : get_object_vars($turn['business']),
        ], $turns), JSON_THROW_ON_ERROR));
    }

    /** The answer as the next question's context needs it: its first sentences, without markdown marks. */
    private function digest(string $answer): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', str_replace('**', '', $answer))), (int) config('cagayan.ask.thread_digest_chars'), '');
    }
}
