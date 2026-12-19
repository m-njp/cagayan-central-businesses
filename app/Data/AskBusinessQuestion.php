<?php

namespace App\Data;

/** What a question asks about businesses: the towns (none for the province), the Business Categories named, the year. */
final readonly class AskBusinessQuestion
{
    /**
     * @param  list<int>  $townIds
     * @param  list<int>  $categoryIds
     */
    public function __construct(
        public array $townIds,
        public array $categoryIds,
        public ?int $year,
        public bool $ranking,
        public string $groupBy = 'category',
        public bool $trends = false,
        public ?string $industry = null,
        public ?int $fromYear = null,
        public ?int $toYear = null,
        public string $sortBy = 'active',
    ) {}
}
