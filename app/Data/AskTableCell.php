<?php

namespace App\Data;

/** One verified figure in an answer table, as a decimal string, with its change from the year before when SQL has one. */
final readonly class AskTableCell
{
    public function __construct(
        public string $value,
        public ?string $change = null,
        public ?string $percentChange = null,
    ) {}
}
