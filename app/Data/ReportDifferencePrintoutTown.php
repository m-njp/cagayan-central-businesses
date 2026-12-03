<?php

namespace App\Data;

final readonly class ReportDifferencePrintoutTown
{
    /** @param  list<ReportDifferenceItem>  $items */
    public function __construct(
        public string $townCode,
        public string $town,
        public array $items,
    ) {}
}
