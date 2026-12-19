<?php

namespace App\Data;

/** A link under an answer: the Kita page an entry describes, an official source, or the COA report page of a figure. */
final readonly class AskSource
{
    public function __construct(
        public string $title,
        public string $url,
    ) {}
}
