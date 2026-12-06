<?php

namespace App\Http\Controllers;

use App\Actions\SpeakAnswer;
use Illuminate\Http\Response;

/** Ask Kita's voice (plan 26-12-06): one part of an answer as WAV audio, which the box plays in order. */
final class SpokenAnswerController extends Controller
{
    public function show(string $spokenAnswer, int $part, SpeakAnswer $speakAnswer): Response
    {
        return response($speakAnswer->handle($spokenAnswer, $part), 200, [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'private, max-age='.((int) config('cagayan.ask.cache_minutes') * 60),
        ]);
    }
}
