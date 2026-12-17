<?php

namespace App\Data;

/**
 * One next step Kita can take after an answer: a short label whose words a reply may name, the question it asks when
 * the visitor answers "yes", and the closing question the server writes under the answer. A null ask is a choice the
 * reply text already lists (the Clarify lines), matched only by its words (plan 26-12-06-ask-kita, Slice 13).
 */
final readonly class AskOffer
{
    public function __construct(
        public string $label,
        public string $question,
        public ?string $ask = null,
    ) {}
}
