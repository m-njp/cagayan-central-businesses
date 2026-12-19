<?php

namespace App\Data;

/**
 * What public pages need to show the Ask Kita box, or null when it is switched off.
 */
final readonly class AskKitaSettings
{
    public function __construct(
        public int $questionMax,
        public int $noteMax,
        public int $recordMaxSeconds,
        public int $silenceSeconds,
        public float $speechRate,
    ) {}

    public static function fromConfig(): ?self
    {
        if (! config('cagayan.ask.enabled')) {
            return null;
        }

        return new self(
            questionMax: (int) config('cagayan.ask.question_max'),
            noteMax: (int) config('cagayan.ask.feedback_note_max'),
            recordMaxSeconds: (int) config('cagayan.ask.record_max_seconds'),
            silenceSeconds: (int) config('cagayan.ask.silence_seconds'),
            speechRate: (float) config('cagayan.ask.speech_rate'),
        );
    }
}
