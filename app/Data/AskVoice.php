<?php

namespace App\Data;

/**
 * How an answer is read aloud: the words Kita speaks, in parts short enough for Groq Orpheus, and the id that fetches
 * each part's audio. The id is null when the browser voice reads it instead (voice off, or a long answer).
 */
final readonly class AskVoice
{
    /**
     * @param  list<string>  $parts
     */
    public function __construct(
        public ?string $id,
        public array $parts,
    ) {}
}
