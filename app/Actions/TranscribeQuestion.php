<?php

namespace App\Actions;

use App\Data\AskTranscript;
use App\Services\AskDailyCap;
use App\Services\GroqSpeech;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\UploadedFile;

/**
 * Writes down a spoken question for Ask Kita. The text goes back to the box, where the visitor reads it before
 * sending or Voice Mode sends it on; nothing is stored here.
 */
final class TranscribeQuestion
{
    public function __construct(
        private readonly GroqSpeech $speech,
        private readonly AskDailyCap $dailyCap,
    ) {}

    public function handle(UploadedFile $audio): AskTranscript
    {
        if (! config('cagayan.ask.enabled')) {
            return new AskTranscript(AskTranscript::OFF);
        }

        if (! $this->dailyCap->take()) {
            return new AskTranscript(AskTranscript::BUSY);
        }

        try {
            $text = $this->speech->transcribe($audio);
        } catch (RequestException $exception) {
            if ($exception->response->status() === 429) {
                return new AskTranscript(AskTranscript::BUSY);
            }

            throw $exception;
        }

        return new AskTranscript(AskTranscript::HEARD, mb_substr($text, 0, (int) config('cagayan.ask.question_max')));
    }
}
