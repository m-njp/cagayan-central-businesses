<?php

namespace App\Data;

/** Multi-year business counts for one PSIC industry, Business Category, type, barangay or town. */
final readonly class AskBusinessTrendSeries
{
    /**
     * @param  non-empty-list<AskBusinessTrendPoint>  $points
     */
    public function __construct(
        public string $label,
        public array $points,
    ) {}
}
