<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Groq's OpenAI-compatible speech endpoints over plain Http, no package (D52): Whisper writes a spoken question down,
 * Orpheus reads an answer aloud. A recording is sent once and kept nowhere: PHP deletes the upload when the request
 * ends. Failures throw, and the caller decides what to show.
 */
final class GroqSpeech
{
    public function transcribe(UploadedFile $audio): string
    {
        $response = $this->client()
            ->acceptJson()
            ->attach('file', (string) file_get_contents($audio->getRealPath()), 'question.'.($audio->guessExtension() ?? 'webm'))
            ->post('audio/transcriptions', [
                'model' => config('cagayan.ask.transcription_model'),
                'prompt' => config('cagayan.ask.transcription_prompt'),
                'response_format' => 'json',
                'temperature' => 0,
            ])
            ->throw();

        return trim((string) $response->json('text'));
    }

    /** WAV audio of at most cagayan.ask.speech_part_max characters, the most Orpheus reads in one request. */
    public function speak(string $text): string
    {
        return $this->client()
            ->post('audio/speech', [
                'model' => config('cagayan.ask.speech_model'),
                'voice' => config('cagayan.ask.speech_voice'),
                'input' => $text,
                'response_format' => 'wav',
            ])
            ->throw()
            ->body();
    }

    private function client(): PendingRequest
    {
        if (blank(config('services.groq.key'))) {
            throw new RuntimeException('Set GROQ_API_KEY in .env first.');
        }

        return Http::baseUrl(rtrim((string) config('services.groq.url'), '/'))
            ->withToken((string) config('services.groq.key'))
            ->timeout((int) config('cagayan.ask.timeout_seconds'));
    }
}
