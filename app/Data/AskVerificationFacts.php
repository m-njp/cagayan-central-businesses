<?php

namespace App\Data;

/**
 * Structured numeric facts passed to AskNumberCheck alongside the context text so multi-year totals, averages and
 * valid counts are verified against true series rather than fragile regex slices of pipe-delimited rows.
 */
final readonly class AskVerificationFacts
{
    /**
     * @param  list<list<float>>  $series  ordered value sequences (one per town/line or business group across years)
     * @param  list<float>  $amounts  exact peso/count values allowed as direct values or operands
     * @param  list<float>  $percents  exact percent values allowed as direct values or operands
     * @param  list<int>  $validCounts  verified integer counts (reporting towns, filtered counts, wish counts)
     */
    public function __construct(
        public array $series = [],
        public array $amounts = [],
        public array $percents = [],
        public array $validCounts = [],
    ) {}
}
