<?php

namespace App\Data;

/**
 * The verified figures an answer may quote, and the requested figures that are not available, which an answer
 * must call Not available rather than zero.
 */
final readonly class AskFinanceContext
{
    /**
     * @param  list<AskFigureRow>  $rows
     * @param  list<AskFigureSpan>  $spans
     * @param  list<string>  $notAvailable
     * @param  list<AskFinanceSummary>  $summaries
     */
    public function __construct(
        public AskFigureQuestion $question,
        public array $rows,
        public array $spans,
        public array $notAvailable,
        public array $summaries = [],
    ) {}
}
