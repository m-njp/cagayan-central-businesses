<?php

namespace App\Data;

/**
 * A table under an answer, built from SQL rows and never written by the model, so no figure in it passes through the
 * model and it costs no tokens. The browser formats the decimal strings with the Economy page's helpers.
 */
final readonly class AskTable
{
    /**
     * @param  list<AskTableColumn>  $columns
     * @param  list<AskTableRow>  $rows
     */
    public function __construct(
        public string $title,
        public array $columns,
        public array $rows,
        public bool $exact = false,
        public ?string $note = null,
        public bool $ranked = false,
    ) {}
}
