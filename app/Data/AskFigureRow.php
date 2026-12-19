<?php

namespace App\Data;

/**
 * One verified figure for an answer, as stored in stats_finance_year. Amounts stay decimal strings. A town row may
 * carry its Income rank among reporting towns; a Sum of Reporting Towns row carries its coverage instead (M27).
 */
final readonly class AskFigureRow
{
    public function __construct(
        public string $town,
        public string $line,
        public int $fiscalYear,
        public string $value,
        public ?string $change,
        public ?string $percentChange,
        public bool $comparable,
        public ?int $restatedIn,
        public ?int $rank,
        public ?int $rankedOf,
        public ?int $reportingTowns,
        public ?int $totalTowns,
        public ?string $sourceUrl,
    ) {}
}
