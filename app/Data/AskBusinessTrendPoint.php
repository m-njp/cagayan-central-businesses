<?php

namespace App\Data;

/** One fiscal year's approved business counts and year-over-year active change (M28). Counts only, never sales. */
final readonly class AskBusinessTrendPoint
{
    public function __construct(
        public int $year,
        public int $active,
        public int $new,
        public int $closed,
        public ?int $activeChange = null,
        public ?string $activePercent = null,
    ) {}
}
