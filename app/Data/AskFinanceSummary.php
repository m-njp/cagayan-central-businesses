<?php

namespace App\Data;

/** SQL-computed summary statistics for one finance line and fiscal year across reporting towns. */
final readonly class AskFinanceSummary
{
    public function __construct(
        public string $line,
        public int $fiscalYear,
        public int $reportingCount,
        public ?string $average,
        public ?string $median,
        public int $positiveCount,
        public int $negativeCount,
        public int $increasedCount,
        public int $decreasedCount,
    ) {}
}
