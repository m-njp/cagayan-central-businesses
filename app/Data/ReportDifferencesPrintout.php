<?php

namespace App\Data;

/** The findings of one report year to print: every municipality with a report, or one. */
final readonly class ReportDifferencesPrintout
{
    /**
     * @param  list<string>  $families
     * @param  list<ReportDifferencePrintoutTown>  $towns
     */
    public function __construct(
        public int $year,
        public array $families,
        public array $towns,
    ) {}
}
