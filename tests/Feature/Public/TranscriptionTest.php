<?php

use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

const ASK_WHISPER = 'https://groq.test/v1/audio/transcriptions';

beforeEach(function () {
    config([
        'services.groq.url' => 'https://groq.test/v1',
        'services.groq.key' => 'test-key',
        'cagayan.ask.enabled' => true,
    ]);
    Http::preventStrayRequests();
});

function spokenQuestion(int $kilobytes = 40, string $type = 'audio/webm'): UploadedFile
{
    return UploadedFile::fake()->create('question.webm', $kilobytes, $type);
}

it('sends the recording to Whisper once and returns the words', function () {
    Http::fake([ASK_WHISPER => Http::response(['text' => ' Magkano ang kita ng Tuguegarao? '])]);

    $this->post(route('public.transcriptions.store'), ['audio' => spokenQuestion()], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'heard', 'text' => 'Magkano ang kita ng Tuguegarao?']]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === ASK_WHISPER
        && $request->isMultipart()
        && collect($request->data())->contains(fn (array $part) => $part['name'] === 'model' && $part['contents'] === config('cagayan.ask.transcription_model'))
        && collect($request->data())->contains(fn (array $part) => $part['name'] === 'file'));
});

it('counts each transcription in the daily cap and says Kita is busy once it is spent', function () {
    config(['cagayan.ask.daily_cap' => 0]);
    Http::fake();

    $this->post(route('public.transcriptions.store'), ['audio' => spokenQuestion()], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.status', 'busy');

    Http::assertNothingSent();
});

it('says Kita is busy when Groq is rate limited', function () {
    Http::fake([ASK_WHISPER => Http::response(['error' => ['message' => 'Rate limit']], 429)]);

    $this->post(route('public.transcriptions.store'), ['audio' => spokenQuestion()], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.status', 'busy');
});

it('sends nothing when the box is switched off', function () {
    config(['cagayan.ask.enabled' => false]);
    Http::fake();

    $this->post(route('public.transcriptions.store'), ['audio' => spokenQuestion()], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('data.status', 'off');

    Http::assertNothingSent();
});

it('rejects a missing, oversized or non-audio upload without sending it', function () {
    Http::fake();
    $send = fn (array $data) => $this->post(route('public.transcriptions.store'), $data, ['Accept' => 'application/json']);

    $send([])->assertJsonValidationErrors('audio');
    $send(['audio' => spokenQuestion((int) config('cagayan.ask.audio_max_kb') + 1)])->assertJsonValidationErrors('audio');
    $send(['audio' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain')])->assertJsonValidationErrors('audio');

    Http::assertNothingSent();
});

it('limits how often one visitor can send a recording', function () {
    Http::fake([ASK_WHISPER => Http::response(['text' => 'What is Kita?'])]);
    $allowed = (int) config('cagayan.ask.requests_per_minute');

    foreach (range(1, $allowed) as $attempt) {
        $this->post(route('public.transcriptions.store'), ['audio' => spokenQuestion()], ['Accept' => 'application/json'])->assertOk();
    }

    $this->post(route('public.transcriptions.store'), ['audio' => spokenQuestion()], ['Accept' => 'application/json'])->assertTooManyRequests();
});
