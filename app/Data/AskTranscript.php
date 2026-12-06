<?php

namespace App\Data;

/** What the visitor said, as Groq Whisper wrote it down, or why nothing was written down. */
final readonly class AskTranscript
{
    public const string HEARD = 'heard';

    public const string BUSY = 'busy';

    public const string OFF = 'off';

    public function __construct(
        public string $status,
        public string $text = '',
    ) {}
}
