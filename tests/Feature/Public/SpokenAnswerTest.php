<?php

use App\Services\SpokenAnswers;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const ASK_ORPHEUS = 'https://groq.test/v1/audio/speech';
const ASK_NO_MATCH = 'https://vector.test/query-data/testing';

beforeEach(function () {
    config([
        'services.upstash_vector.url' => 'https://vector.test',
        'services.upstash_vector.token' => 'test-token',
        'services.groq.url' => 'https://groq.test/v1',
        'services.groq.key' => 'test-key',
        'cagayan.ask.namespace' => 'testing',
        'cagayan.ask.enabled' => true,
        'cagayan.ask.speech_voice' => 'autumn',
    ]);
    Http::preventStrayRequests();
});

function spokenPart(string $id, int $part = 0): string
{
    return route('public.spoken-answers.show', ['spokenAnswer' => $id, 'part' => $part]);
}

it('reads amounts and fiscal years in words, in parts no longer than Orpheus takes', function () {
    $long = 'Kita shows '.str_repeat('the Income and Expenses of every town ', 8).'in one table.';
    $voice = app(SpokenAnswers::class)->register("Income was ₱1.47B (₱1,470,000,000.00) in FY2024.\n- Expenses fell -₱2.5M. {$long}");

    expect($voice->id)->toMatch('/^[a-f0-9]{40}$/')
        ->and(array_slice($voice->parts, 0, 2))->toBe(['Income was 1.47 billion pesos in fiscal year 2024.', 'Expenses fell minus 2.5 million pesos.'])
        ->and(count($voice->parts))->toBeGreaterThan(3)
        ->and(collect($voice->parts)->every(fn (string $part) => mb_strlen($part) <= config('cagayan.ask.speech_part_max')))->toBeTrue();
});

it('keeps the first part short so the first sound comes sooner, and loses no words', function () {
    $sentence = 'Kita shows the Income, Expenses and Net Income of every town in Cagayan, from the audit reports of the Commission on Audit, for every year it has.';
    $parts = app(SpokenAnswers::class)->parts($sentence.' That is all.');

    expect(mb_strlen($parts[0]))->toBeLessThanOrEqual(config('cagayan.ask.speech_first_part_max'))
        ->and(count($parts))->toBe(3)
        ->and(implode(' ', $parts))->toBe($sentence.' That is all.');
});

it('gives each answer its spoken parts and a voice, and leaves busy replies to the browser', function () {
    Http::fake([ASK_NO_MATCH => Http::sequence()
        ->push(['result' => []])
        ->push(['result' => [['id' => 'entry', 'score' => 0.8, 'metadata' => ['title' => 'Map', 'text' => 'The map.', 'page' => null, 'source_url' => null]]]])]);

    $this->postJson(route('public.answers.store'), ['question' => 'Where is the moon?'])
        ->assertOk()
        ->assertJsonPath('data.status', 'not_found')
        ->assertJsonPath('data.voice.id', fn (?string $id) => $id !== null)
        ->assertJsonPath('data.voice.parts.0', 'I do not have that in Kita yet.');

    config(['cagayan.ask.daily_cap' => 0]);

    $this->postJson(route('public.answers.store'), ['question' => 'How do I use the map?'])
        ->assertOk()
        ->assertJsonPath('data.status', 'busy')
        ->assertJsonPath('data.voice', null);
});

it('sends each part to Orpheus once, then plays it from the cache', function () {
    Http::fake([ASK_ORPHEUS => Http::response('RIFF-audio', 200, ['Content-Type' => 'audio/wav'])]);
    $voice = app(SpokenAnswers::class)->register('Income was ₱1.47B in FY2024.');

    $this->get(spokenPart($voice->id))->assertOk()->assertHeader('Content-Type', 'audio/wav');
    expect($this->get(spokenPart($voice->id))->assertOk()->getContent())->toBe('RIFF-audio');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === ASK_ORPHEUS
        && $request['model'] === config('cagayan.ask.speech_model')
        && $request['voice'] === 'autumn'
        && $request['input'] === 'Income was 1.47 billion pesos in fiscal year 2024.'
        && $request['response_format'] === 'wav');
});

it('voices only parts the server wrote', function () {
    Http::fake();
    $voice = app(SpokenAnswers::class)->register('One sentence.');

    $this->get(spokenPart(str_repeat('a', 40)))->assertNotFound();
    $this->get(spokenPart($voice->id, 1))->assertNotFound();

    Http::assertNothingSent();
});

it('counts each part in the daily cap and says busy once it is spent', function () {
    config(['cagayan.ask.daily_cap' => 0]);
    Http::fake();
    $voice = app(SpokenAnswers::class)->register('One sentence.');

    $this->get(spokenPart($voice->id))->assertTooManyRequests();

    Http::assertNothingSent();
});

it('answers a failed Orpheus call with a status the box reads with the browser voice', function (int $groqStatus, int $status) {
    Http::fake([ASK_ORPHEUS => Http::response(['error' => 'x'], $groqStatus)]);
    $voice = app(SpokenAnswers::class)->register('One sentence.');

    $this->get(spokenPart($voice->id))->assertStatus($status);
})->with([
    'Groq limit' => [429, 429],
    'Groq error' => [500, 503],
]);

it('leaves the reading to the browser when the voice is off or the answer is long', function () {
    config(['cagayan.ask.speech_parts_max' => 2]);
    expect(app(SpokenAnswers::class)->register('One. Two. Three.')->id)->toBeNull();

    config(['cagayan.ask.speech_voice' => '']);
    $voice = app(SpokenAnswers::class)->register('One.');
    expect($voice->id)->toBeNull()->and($voice->parts)->toBe(['One.']);
});

it('stops voicing when Ask Kita is off', function () {
    Http::fake();
    $voice = app(SpokenAnswers::class)->register('One sentence.');
    config(['cagayan.ask.enabled' => false]);

    $this->get(spokenPart($voice->id))->assertNotFound();

    Http::assertNothingSent();
});

it('limits how many parts one visitor fetches a minute', function () {
    config(['cagayan.ask.speech_per_minute' => 2]);
    Http::fake([ASK_ORPHEUS => Http::response('RIFF-audio')]);
    $voice = app(SpokenAnswers::class)->register('One sentence.');

    $this->get(spokenPart($voice->id))->assertOk();
    $this->get(spokenPart($voice->id))->assertOk();
    $this->get(spokenPart($voice->id))->assertTooManyRequests();
});
