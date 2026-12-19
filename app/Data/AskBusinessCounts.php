<?php

namespace App\Data;

/** Business counts and optional multi-year trends grouped by industry, category, type, barangay or town (M28). */
final readonly class AskBusinessCounts
{
    /**
     * @param  list<AskBusinessRow>  $rows
     * @param  list<AskBusinessTrendSeries>  $series
     * @param  list<int>  $years
     */
    public function __construct(
        public string $scope,
        public string $groupedBy,
        public int $year,
        public array $rows,
        public array $series = [],
        public array $years = [],
        public bool $simulated = true,
    ) {}
}
