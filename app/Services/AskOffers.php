<?php

namespace App\Services;

use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskOffer;
use App\Data\AskTable;
use App\Data\AskWishes;
use App\Enums\AskQuestionKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The next steps Kita offers under an answer, with no model call (plan 26-12-06-ask-kita, Slice 12): what the answer
 * left out (the full history, the full ranking, a table, an explanation). The model ends its answer by offering the
 * first one; a tap sends its question, and "yes" takes it. Each question is worded so the word lists read it as meant.
 */
final class AskOffers
{
    private const int MAX = 2;

    /** Words a yes may carry without asking something new. */
    private const array YES_FILLER = [
        'yes', 'yeah', 'sure', 'ok', 'okay', 'please', 'pls', 'po', 'thanks', 'thank', 'you', 'go', 'ahead', 'do', 'it',
        'that', 'this', 'one', 'the', 'a', 'first', 'second', '2nd', 'other', 'last', 'pangalawa', 'una', 'yung', 'yan',
        'ito', 'na', 'lang', 'show', 'me', 'kita',
    ];

    /** Words a no may carry without asking something new. */
    private const array NO_FILLER = [
        'thanks', 'thank', 'you', 'po', 'na', 'lang', 'muna', 'salamat', 'im', 'i', 'am', 'good', 'fine', 'ok', 'okay',
        'not', 'now', 'need', 'that', 'it', 'kita',
    ];

    public function __construct(private readonly FinanceYears $financeYears) {}

    /**
     * @param  list<AskTable>  $tables
     * @param  list<array{question: string}>  $turns
     * @return list<AskOffer>
     */
    public function for(
        AskQuestionKind $kind,
        ?AskFigureQuestion $figures,
        ?AskBusinessQuestion $business,
        array $tables,
        array $turns,
        ?AskWishes $wishes = null,
    ): array {
        $offers = match (true) {
            $wishes !== null => [
                $tables === [] ? new AskOffer('Full Wish List', 'Show all business wishes as a table') : null,
                new AskOffer('Business Trends', 'How are business categories trending over the years?'),
                new AskOffer('Suggest a Business', 'How do I suggest a business?'),
            ],
            $figures !== null && $figures->ranking => $this->ranking($figures, $tables),
            $figures !== null && count($figures->townIds) > 1 => [
                $figures->allYears ? null : new AskOffer('Compare Over All Years', 'Compare '.$this->towns($figures->townIds).' '.$this->lines($figures->lineCodes).' over all years'),
                $tables === [] ? new AskOffer('Show as a Table', 'Show it as a table') : null,
            ],
            $figures !== null && $figures->townIds !== [] => $this->town($figures, $tables),
            $figures !== null => [
                new AskOffer('Rank the Towns', 'Rank all towns by '.$this->line($figures->lineCodes[0])." in FY{$figures->toYear}"),
                $tables === [] ? new AskOffer('Show as a Table', 'Show it as a table') : null,
            ],
            $business !== null => [
                $business->groupBy === 'industry' ? null : new AskOffer('By Industry', 'How many businesses are there '.$this->place($business->townIds).' by industry?'),
                $business->trends ? null : new AskOffer('Trend Over Time', 'How are businesses '.$this->place($business->townIds).' trending over the years?'),
                $tables === [] ? new AskOffer('Show as a Table', 'Show it as a table') : null,
            ],
            $kind === AskQuestionKind::StartBusiness => [
                new AskOffer('Business to Start', 'What business should I start in Tuguegarao?'),
                new AskOffer('Business Trends', 'How are businesses trending?'),
            ],
            default => $this->starterOffers(),
        };

        return $this->tidy($offers, $turns);
    }

    /**
     * The offer after a format-only reply that just added a table or exact amounts.
     *
     * @param  list<array{question: string}>  $turns
     * @return list<AskOffer>
     */
    public function afterTable(?AskFigureQuestion $figures, ?AskBusinessQuestion $business, array $turns): array
    {
        $offer = match (true) {
            $figures !== null && $figures->ranking => new AskOffer('Explain the Gaps', 'Explain the gap between the highest and lowest '.$this->line($figures->lineCodes[0])." in FY{$figures->toYear}"),
            $figures !== null && $figures->townIds !== [] => new AskOffer('Explain the Highlights', 'Explain '.$this->towns($figures->townIds).' '.$this->lines($figures->lineCodes)." from {$figures->fromYear} to {$figures->toYear}"),
            $business !== null => new AskOffer('Explain the Highlights', 'Explain the business trends '.$this->place($business->townIds)),
            default => null,
        };

        return $this->tidy([$offer], $turns);
    }

    /**
     * @param  list<array{question: string}>  $turns
     * @return list<AskOffer>
     */
    public function starters(array $turns = []): array
    {
        return $this->tidy($this->starterOffers(), $turns);
    }

    /**
     * Lines to rank by when a ranking named none.
     *
     * @return list<AskOffer>
     */
    public function rankingLines(): array
    {
        $year = $this->financeYears->publishedLastYear();

        return [
            new AskOffer('Rank by Income', "Rank all towns by Income in FY{$year}"),
            new AskOffer('Rank by Expenses', "Rank all towns by Expenses in FY{$year}"),
            new AskOffer('Rank by Net Income', "Rank all towns by Net Income in FY{$year}"),
        ];
    }

    /**
     * @param  list<array{question: string}>  $turns
     * @return list<AskOffer>
     */
    public function forTown(int $townId, array $turns = []): array
    {
        $town = $this->townName($townId);
        $year = $this->financeYears->publishedLastYear();

        return $this->tidy([
            new AskOffer('Latest Finances', "How is {$town} doing in FY{$year}?"),
            new AskOffer('Full History', "Show {$town} Income, Expenses and Net Income over all years"),
        ], $turns);
    }

    /**
     * The offer a short "yes" (or "the second one", or an offer's own words) takes: the second for "second" or
     * "pangalawa", the one whose label words it names, or the first. Null when the message says anything beyond that
     * ("ok, what about Baggao?" is a new question).
     *
     * @param  list<AskOffer>  $offered
     */
    public function taken(string $message, array $offered): ?AskOffer
    {
        if ($offered === []) {
            return null;
        }

        $text = ' '.$this->plain($message).' ';
        $affirm = $this->leading($text, config('cagayan.ask.affirm_words'));
        $words = array_values(array_filter(explode(' ', trim(substr($text, strlen((string) $affirm))))));
        $labelWords = array_merge(...array_map(fn (AskOffer $offer): array => explode(' ', $this->plain($offer->label)), $offered));

        if (array_diff($words, [...self::YES_FILLER, ...$labelWords]) !== []) {
            return null;
        }

        // Without a yes, only an ordinal ("the second one") or an offer's own words ("full history") pick an offer.
        $picks = preg_match('/ (first|una|second|2nd|pangalawa|other|last) /', $text) === 1
            || ($words !== [] && array_diff($words, $labelWords) === []);

        if ($affirm === null && ! $picks) {
            return null;
        }

        if (isset($offered[1]) && preg_match('/ (second|2nd|pangalawa|other|last) /', $text) === 1) {
            return $offered[1];
        }

        foreach ($offered as $offer) {
            foreach (explode(' ', $this->plain($offer->label)) as $word) {
                if (strlen($word) > 3 && str_contains($text, " {$word} ")) {
                    return $offer;
                }
            }
        }

        return $offered[0];
    }

    /** Whether a message only turns the offer down ("no", "no thanks", "hindi na po"), asking nothing new. */
    public function declines(string $message): bool
    {
        $text = ' '.$this->plain($message).' ';
        $decline = $this->leading($text, config('cagayan.ask.decline_words'));

        if ($decline === null) {
            return false;
        }

        $rest = array_filter(explode(' ', trim(substr($text, strlen($decline) + 1))));

        return array_diff($rest, self::NO_FILLER) === [];
    }

    /**
     * The offers as the model reads them, so its closing question offers only what a tap or a "yes" can do.
     *
     * @param  list<AskOffer>  $offers
     */
    public function prompt(array $offers): string
    {
        if ($offers === []) {
            return '';
        }

        $items = array_map(fn (AskOffer $offer, int $index): string => ($index + 1).") {$offer->label}: {$offer->question}", $offers, array_keys($offers));

        return 'OFFERS: '.implode(' ', $items);
    }

    public function townName(int $id): string
    {
        return $this->townLabel($id);
    }

    /** @return list<AskOffer> */
    private function starterOffers(): array
    {
        return [
            new AskOffer('Tuguegarao City Finances', 'How is Tuguegarao City doing?'),
            new AskOffer('Top Earning Town', 'Which town has the highest income?'),
            new AskOffer('Business to Start', 'What business should I start in Tuguegarao?'),
            new AskOffer('Business Trends', 'How are businesses trending?'),
        ];
    }

    /**
     * @param  list<AskTable>  $tables
     * @return list<?AskOffer>
     */
    private function ranking(AskFigureQuestion $figures, array $tables): array
    {
        $line = $this->line($figures->lineCodes[0]);
        $leader = $this->leader($tables);

        if ($tables !== []) {
            return [
                new AskOffer('Explain the Gaps', "Explain the gap between the highest and lowest {$line} in FY{$figures->toYear}"),
                $leader === null ? null : new AskOffer("{$leader} History", "Show {$leader} {$line} over all years"),
            ];
        }

        return [
            new AskOffer('Full Ranking', "Rank all towns by {$line} in FY{$figures->toYear}"),
            $figures->filter === 'deficit'
                ? new AskOffer('Highest Instead', "Which town had the highest {$line} in FY{$figures->toYear}?")
                : ($figures->sortDirection === 'asc'
                    ? new AskOffer('Highest Instead', "Which town had the highest {$line} in FY{$figures->toYear}?")
                    : new AskOffer('Lowest Instead', "Which town had the lowest {$line} in FY{$figures->toYear}?")),
        ];
    }

    /**
     * @param  list<AskTable>  $tables
     * @return list<?AskOffer>
     */
    private function town(AskFigureQuestion $figures, array $tables): array
    {
        $town = $this->towns($figures->townIds);
        $lines = $this->lines($figures->lineCodes);
        $first = $this->line($figures->lineCodes[0]);

        if ($figures->allYears || $figures->fromYear !== $figures->toYear) {
            return [
                $tables === [] ? new AskOffer('Show as a Table', 'Show it as a table') : null,
                new AskOffer('Explain the Trend', "Explain the trend of {$town} {$first} over all years"),
                new AskOffer('How It Ranks', "Rank all towns by {$first} in FY{$figures->toYear}"),
            ];
        }

        return [
            new AskOffer('Full History', "Show {$town} {$lines} over all years"),
            new AskOffer('How It Ranks', "Rank all towns by {$first} in FY{$figures->toYear}"),
        ];
    }

    /**
     * Drops empty offers and any whose question was already asked in this conversation, keeping at most two.
     *
     * @param  list<?AskOffer>  $offers
     * @param  list<array{question: string}>  $turns
     * @return list<AskOffer>
     */
    private function tidy(array $offers, array $turns): array
    {
        $asked = array_map(fn (array $turn): string => $this->plain($turn['question']), $turns);
        $kept = [];

        foreach ($offers as $offer) {
            if ($offer === null || in_array($this->plain($offer->question), $asked, true) || isset($kept[$this->plain($offer->question)])) {
                continue;
            }

            $kept[$this->plain($offer->question)] = $offer;
        }

        return array_slice(array_values($kept), 0, self::MAX);
    }

    /**
     * The longest of the words the text starts with, padded with a leading space, or null.
     *
     * @param  list<string>  $words
     */
    private function leading(string $text, array $words): ?string
    {
        $found = null;

        foreach ($words as $word) {
            $phrase = ' '.$this->plain($word);

            if (str_starts_with($text, $phrase.' ') && strlen($phrase) > strlen((string) $found)) {
                $found = $phrase;
            }
        }

        return $found;
    }

    /** @param  list<AskTable>  $tables */
    private function leader(array $tables): ?string
    {
        $first = $tables[0]->rows[0]->label ?? null;

        return $first === null || $first === 'Sum of Reporting Towns' ? null : $first;
    }

    /** @param  list<int>  $townIds */
    private function place(array $townIds): string
    {
        return $townIds === [] ? 'in Cagayan' : 'in '.$this->towns($townIds);
    }

    /** @param  list<int>  $townIds */
    private function towns(array $townIds): string
    {
        $names = array_map(fn (int $id): string => $this->townName($id), $townIds);

        return count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : (string) ($names[0] ?? '');
    }

    /** @param  list<string>  $codes */
    private function lines(array $codes): string
    {
        $labels = array_map(fn (string $code): string => $this->line($code), $codes);

        return count($labels) > 1 ? implode(', ', array_slice($labels, 0, -1)).' and '.end($labels) : (string) ($labels[0] ?? '');
    }

    private function townLabel(int $id): string
    {
        return (string) (once(fn (): array => DB::table('municipalities')->pluck('name', 'id')->all())[$id] ?? '');
    }

    private function line(string $code): string
    {
        return (string) (once(fn (): array => DB::table('finance_lines')->pluck('label', 'code')->all())[$code] ?? $code);
    }

    private function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text)))));
    }
}
