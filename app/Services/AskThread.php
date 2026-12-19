<?php

namespace App\Services;

use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskOffer;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;

/**
 * The conversation an answer remembers, sealed by the server: the last turns' questions, a digest of each answer,
 * what each asked for and the offer behind its closing question (so a later "yes" takes the right one). The browser
 * keeps the token and sends it back; it cannot read or tamper with it, and nothing is stored on the server
 * (privacy-rules.md, P16).
 */
final class AskThread
{
    /**
     * @return list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion, offers: list<AskOffer>}>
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
            'figures' => is_array($turn['figures'] ?? null) ? $this->figureQuestion($turn['figures']) : null,
            'business' => is_array($turn['business'] ?? null) ? $this->businessQuestion($turn['business']) : null,
            'offers' => array_values(array_map(
                fn (array $offer): AskOffer => new AskOffer((string) $offer['label'], (string) $offer['question'], isset($offer['ask']) ? (string) $offer['ask'] : null),
                array_filter((array) ($turn['offers'] ?? []), is_array(...)),
            )),
        ], (array) ($payload['turns'] ?? [])));
    }

    /**
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion, offers: list<AskOffer>}>  $turns
     * @param  list<AskOffer>  $offers
     */
    public function seal(array $turns, string $question, string $answer, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business, array $offers = []): string
    {
        $turns[] = ['question' => $question, 'digest' => $this->digest($answer), 'figures' => $figures, 'business' => $business, 'offers' => $offers];

        return Crypt::encryptString(json_encode([
            'at' => now()->getTimestamp(),
            'turns' => array_map(fn (array $turn): array => [
                'question' => $turn['question'],
                'digest' => $turn['digest'],
                'figures' => $turn['figures'] === null ? null : get_object_vars($turn['figures']),
                'business' => $turn['business'] === null ? null : get_object_vars($turn['business']),
                'offers' => array_map(fn (AskOffer $offer): array => get_object_vars($offer), $turn['offers']),
            ], array_slice($turns, -(int) config('cagayan.ask.history_turns'))),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  list<array{question: string, digest: string, figures: ?AskFigureQuestion, business: ?AskBusinessQuestion, offers: list<AskOffer>}>  $turns
     */
    public function signature(array $turns): string
    {
        return $turns === [] ? 'new' : hash('sha256', json_encode(array_map(fn (array $turn): array => [
            $turn['question'], $turn['digest'], $turn['figures'] === null ? null : get_object_vars($turn['figures']),
            $turn['business'] === null ? null : get_object_vars($turn['business']),
            array_map(fn (AskOffer $offer): array => get_object_vars($offer), $turn['offers']),
        ], $turns), JSON_THROW_ON_ERROR));
    }

    private function digest(string $answer): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', str_replace('**', '', $answer))), (int) config('cagayan.ask.thread_digest_chars'), '');
    }

    /** @param  array<string, mixed>  $data */
    private function figureQuestion(array $data): AskFigureQuestion
    {
        return new AskFigureQuestion(
            townIds: array_values(array_map('intval', (array) ($data['townIds'] ?? []))),
            lineCodes: array_values(array_map('strval', (array) ($data['lineCodes'] ?? []))),
            fromYear: (int) $data['fromYear'],
            toYear: (int) $data['toYear'],
            namedSpan: (bool) ($data['namedSpan'] ?? false),
            ranking: (bool) ($data['ranking'] ?? false),
            sortBy: (string) ($data['sortBy'] ?? 'value'),
            sortDirection: (string) ($data['sortDirection'] ?? 'desc'),
            filter: (string) ($data['filter'] ?? 'all'),
            allYears: (bool) ($data['allYears'] ?? false),
        );
    }

    /** @param  array<string, mixed>  $data */
    private function businessQuestion(array $data): AskBusinessQuestion
    {
        return new AskBusinessQuestion(
            townIds: array_values(array_map('intval', (array) ($data['townIds'] ?? []))),
            categoryIds: array_values(array_map('intval', (array) ($data['categoryIds'] ?? []))),
            year: isset($data['year']) ? (int) $data['year'] : null,
            ranking: (bool) ($data['ranking'] ?? false),
            groupBy: (string) ($data['groupBy'] ?? 'category'),
            trends: (bool) ($data['trends'] ?? false),
            industry: isset($data['industry']) ? (string) $data['industry'] : null,
            fromYear: isset($data['fromYear']) ? (int) $data['fromYear'] : null,
            toYear: isset($data['toYear']) ? (int) $data['toYear'] : null,
            sortBy: (string) ($data['sortBy'] ?? 'active'),
        );
    }
}
