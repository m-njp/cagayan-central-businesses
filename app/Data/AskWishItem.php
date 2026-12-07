<?php

namespace App\Data;

/**
 * One public aggregate entry from the Home Business Wish Word Cloud (label and count only, no private reason). A wished
 * Business Type carries that type's active businesses in the wish town (metrics.md M17) while simulated records are on.
 */
final readonly class AskWishItem
{
    public function __construct(
        public string $label,
        public int $count,
        public string $kind,
        public ?int $active = null,
    ) {}
}
