<?php

namespace App\Data;

/** A parser check result for one report, from data/towns/finances/issues; `line` is empty when it concerns the whole report. */
final readonly class FinanceIssue
{
    public function __construct(
        public string $severity,
        public string $kind,
        public string $message,
        public ?string $location,
        public string $line,
        public ?int $fiscalYear,
    ) {}
}
