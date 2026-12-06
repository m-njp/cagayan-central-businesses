<?php

namespace App\Data;

/** The change between two named fiscal years of one town and line, computed in SQL (metrics.md M26, spans). */
final readonly class AskFigureSpan
{
    public function __construct(
        public string $town,
        public string $line,
        public int $fromYear,
        public int $toYear,
        public string $fromValue,
        public string $toValue,
        public string $change,
        public ?string $percentChange,
    ) {}
}
