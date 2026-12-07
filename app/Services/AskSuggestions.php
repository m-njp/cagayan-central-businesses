<?php

namespace App\Services;

use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskTable;
use App\Enums\AskQuestionKind;
use Illuminate\Support\Facades\DB;

/**
 * Up to three follow-up questions under an answer, written from what the question asked for, with no model call. Each
 * is a whole question Kita reads on its own ("Rank All Towns by Liabilities in FY2025"), so a tap is answered even
 * without the conversation, and a repeated tap is answered from the cache.
 */
final class AskSuggestions
{
    private const array DEFAULTS = ['Which Town Has the Highest Income?', 'How Is Tuguegarao Doing?', 'What Is Net Income?', 'What Are Liabilities?'];

    public function __construct(private readonly FinanceYears $financeYears) {}

    /**
     * @param  list<AskTable>  $tables
     * @return list<string>
     */
    public function for(AskQuestionKind $kind, ?AskFigureQuestion $figures, ?AskBusinessQuestion $business, array $tables, bool $exact, string $question): array
    {
        $format = match (true) {
            $tables === [] && $figures !== null => 'Show as a Table',
            ! $exact && $figures !== null => 'Show Exact Amounts',
            default => null,
        };

        $suggestions = match (true) {
            $figures !== null && ($figures->ranking || count($figures->townIds) > 1) => [
                $format,
                'What Is '.$this->line($figures->lineCodes[0]).'?',
                $this->leader($tables) === null ? null : $this->leader($tables).' '.$this->line($figures->lineCodes[0]).' Over the Years',
            ],
            $figures !== null && $figures->townIds !== [] => [
                $format,
                'Rank All Towns by '.$this->line($figures->lineCodes[0])." in FY{$figures->toYear}",
                $this->town($figures->townIds[0]).' '.(in_array('position.liabilities', $figures->lineCodes, true) ? 'Income' : 'Liabilities'),
            ],
            $business !== null => [
                'Which Town Has the Most Businesses?',
                $business->townIds === [] ? null : $this->town($business->townIds[0]).' Income',
                'What Is a Business Category?',
            ],
            $kind === AskQuestionKind::StartBusiness => ['How Do I Use the Businesses Page?', 'Which Town Has the Most Businesses?', 'What Is Kita?'],
            default => self::DEFAULTS,
        };

        return $this->tidy($suggestions, $question);
    }

    public function townName(int $id): string
    {
        return $this->town($id);
    }

    /** @return list<string> */
    public function rankingLines(): array
    {
        $year = $this->financeYears->publishedLastYear();

        return ["Highest Income in FY{$year}", "Highest Expenses in FY{$year}", "Highest Net Income in FY{$year}"];
    }

    /** @return list<string> */
    public function forTown(int $townId): array
    {
        $town = $this->town($townId);

        return ["{$town} Income", "{$town} Liabilities", "{$town} Expenses"];
    }

    /** @return list<string> */
    public function defaults(string $question = ''): array
    {
        return $this->tidy(self::DEFAULTS, $question);
    }

    /**
     * @param  list<?string>  $suggestions
     * @return list<string>
     */
    private function tidy(array $suggestions, string $question): array
    {
        $asked = mb_strtolower(trim($question, " ?\t\n"));

        return array_slice(array_values(array_unique(array_filter(
            $suggestions,
            fn (?string $suggestion): bool => $suggestion !== null && mb_strtolower(trim($suggestion, ' ?')) !== $asked,
        ))), 0, 3);
    }

    /** @param  list<AskTable>  $tables */
    private function leader(array $tables): ?string
    {
        $first = $tables[0]->rows[0]->label ?? null;

        return $first === null || $first === 'Sum of Reporting Towns' ? null : $first;
    }

    private function town(int $id): string
    {
        return (string) once(fn (): array => DB::table('municipalities')->pluck('name', 'id')->all())[$id];
    }

    private function line(string $code): string
    {
        return (string) (once(fn (): array => DB::table('finance_lines')->pluck('label', 'code')->all())[$code] ?? $code);
    }
}
