<?php

namespace App\Data;

use App\Enums\AskAnswerStatus;

/**
 * What the Ask Kita box shows for one question: the answer text, its status, the tables built from SQL, the links it
 * was written from, how it is read aloud, and the signed thread the next question sends back. The offer behind the
 * closing question rides along inside the server (cache and thread); the reply the box gets carries none.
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
