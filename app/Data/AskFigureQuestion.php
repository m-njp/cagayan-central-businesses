<?php

namespace App\Data;

/** What a question asks for in figures: the towns, the finance lines and the fiscal years, read from its words. */
final readonly class AskFigureQuestion
{
    /**
     * @param  list<int>  $townIds
     * @param  list<string>  $lineCodes
     */
    public function __construct(
        public array $townIds,
        public array $lineCodes,
        public int $fromYear,
        public int $toYear,
        public bool $namedSpan,
        public bool $ranking,
        public string $sortBy = 'value',
        public string $sortDirection = 'desc',
        public string $filter = 'all',
        public bool $allYears = false,
    ) {}
}
