<?php

namespace App\Data;

/**
 * One next step Kita offers under an answer: a short Title Case label for the link and the question it asks when the
 * visitor taps it or answers "yes" (plan 26-12-06-ask-kita, Slice 12).
 */
final readonly class AskOffer
{
    public function __construct(
        public string $label,
        public string $question,
    ) {}
}
