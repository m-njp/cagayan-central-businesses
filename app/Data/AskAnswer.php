<?php

namespace App\Data;

use App\Enums\AskAnswerStatus;

/**
 * What the Ask Kita box shows for one question: the answer text, its status, the tables built from SQL, the links it
 * was written from, the next steps it offers (a tap or a "yes" asks them), how it is read aloud, and the signed thread
 * the next question sends back.
 */
final readonly class AskAnswer
{
    /**
     * @param  list<AskSource>  $sources
     * @param  list<AskTable>  $tables
     * @param  list<AskOffer>  $offers
     * @param  list<AskSource>  $links
     */
    public function __construct(
        public AskAnswerStatus $status,
        public string $text,
        public array $sources = [],
        public ?AskVoice $voice = null,
        public array $tables = [],
        public array $offers = [],
        public ?string $thread = null,
        public array $links = [],
    ) {}
}
