<?php

namespace App\Data;

/** One column of an answer table: a fiscal year or a count, and how its cells read (pesos, a count). */
final readonly class AskTableColumn
{
    public function __construct(
        public string $label,
        public string $unit,
    ) {}
}
