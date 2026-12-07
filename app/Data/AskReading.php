<?php

namespace App\Data;

use App\Enums\AskAct;
use App\Enums\AskTopic;

/**
 * What one message to Ask Kita asks for, read by the word lists (AskFigureIntent::reading): the towns, lines, Business
 * Categories, years and glossary terms it names, whether it ranks or follows the previous turn, and how to show it.
 */
final readonly class AskReading
{
    /**
     * @param  list<int>  $townIds
     * @param  list<string>  $lineCodes
     * @param  list<int>  $categoryIds
     * @param  list<int>  $years
     * @param  list<string>  $terms  glossary entry titles the message asks the meaning of
     */
    public function __construct(
        public AskAct $act,
        public AskTopic $topic,
        public array $townIds,
        public array $lineCodes,
        public array $categoryIds,
        public array $years,
        public array $terms,
        public bool $province,
        public bool $ranking,
        public bool $followsPrevious,
        public bool $table,
        public bool $exact,
        public bool $expound,
    ) {}
}
