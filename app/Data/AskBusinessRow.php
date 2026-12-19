<?php

namespace App\Data;

/** Active, new and closed businesses for one group in one year (metrics.md M28). Counts only, never sales. */
final readonly class AskBusinessRow
{
    public function __construct(
        public string $label,
        public int $active,
        public int $new,
        public int $closed,
    ) {}
}
