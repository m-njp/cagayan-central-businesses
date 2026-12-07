<?php

namespace App\Data;

/** Parsed reply from Groq's chat/completions endpoint when tools are offered: prose content and/or tool calls. */
final readonly class GroqReply
{
    /**
     * @param  list<array{id: string, name: string, arguments: array<string, mixed>}>  $toolCalls
     * @param  array<string, mixed>|null  $rawMessage
     */
    public function __construct(
        public ?string $content,
        public array $toolCalls = [],
        public ?array $rawMessage = null,
    ) {}
}
