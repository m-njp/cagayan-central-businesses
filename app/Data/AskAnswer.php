<?php

namespace App\Data;

use App\Enums\AskAnswerStatus;

/** What the Ask Kita box shows for one question: the answer text, its status, the links it was written from and how it is read aloud. */
final readonly class AskAnswer
{
    /**
     * @param  list<AskSource>  $sources
     */
    public function __construct(
        public AskAnswerStatus $status,
        public string $text,
        public array $sources = [],
        public ?AskVoice $voice = null,
    ) {}
}
