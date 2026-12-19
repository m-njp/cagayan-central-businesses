<?php

namespace App\Data;

/** Public aggregate wish tallies powering the Home Word Cloud, used for business-idea questions with Sample Data framing. */
final readonly class AskWishes
{
    /**
     * @param  list<AskWishItem>  $items
     */
    public function __construct(
        public string $town,
        public string $asOf,
        public string $period,
        public string $sourceLabel,
        public array $items,
        public int $totalWishes,
    ) {}
}
