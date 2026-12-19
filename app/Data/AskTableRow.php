<?php

namespace App\Data;

/** One row of an answer table. A null cell is Not available, never zero. */
final readonly class AskTableRow
{
    /**
     * @param  list<?AskTableCell>  $cells
     */
    public function __construct(
        public string $label,
        public array $cells,
    ) {}
}
