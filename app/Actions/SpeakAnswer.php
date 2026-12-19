<?php

namespace App\Actions;

use App\Services\AskDailyCap;
use App\Services\GroqSpeech;
use App\Services\SpokenAnswers;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One part of an answer in Kita's voice, as WAV audio. Only parts the server registered with an answer can be voiced,
 * and each part costs one Orpheus call, counted in the daily cap, then stays cached as long as the answer. Every
 * failure is an HTTP status, and the box reads the rest with the browser voice.
 */
final class SpeakAnswer
{
    public function __construct(
        private readonly SpokenAnswers $spoken,
        private readonly GroqSpeech $speech,
        private readonly AskDailyCap $dailyCap,
    ) {}

    public function handle(string $id, int $part): string
    {
        abort_unless((bool) config('cagayan.ask.enabled'), 404);

        $text = $this->spoken->part($id, $part);
        abort_if($text === null, 404);

        $key = "ask:voice:{$id}:{$part}";
        $audio = Cache::get($key);

        if (is_string($audio)) {
            return $audio;
        }

        abort_unless($this->dailyCap->take(), 429);

        try {
            $audio = $this->speech->speak($text);
        } catch (RequestException $exception) {
            Log::warning('Ask Kita voice call failed', ['status' => $exception->response->status()]);
            abort($exception->response->status() === 429 ? 429 : 503);
        } catch (Throwable $exception) {
            Log::warning('Ask Kita voice call failed', ['error' => class_basename($exception)]);
            abort(503);
        }

        Cache::put($key, $audio, now()->addMinutes((int) config('cagayan.ask.cache_minutes')));

        return $audio;
    }
}
