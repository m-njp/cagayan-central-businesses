<?php

namespace App\Data;

/** Business counts an answer may quote, grouped by Business Category or by town, for one year (M28). */
final readonly class AskBusinessCounts
{
    /**
     * @param  list<AskBusinessRow>  $rows
     */
    public function __construct(
        public string $scope,
        public string $groupedBy,
        public int $year,
        public array $rows,
    ) {}
}
