import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    canRetry,
    historyOf,
    keepsTalking,
    orbStateFor,
    parseAnswer,
    sentences,
    spokenParts,
    waitStep,
} from '../../resources/js/lib/ask-kita.ts';

void test('the wait line warms up as the answer takes longer', () => {
    assert.deepEqual(
        [0, 3.9, 4, 9, 16, 40].map((seconds) => waitStep(seconds).line),
        [
            'Looking through the reports',
            'Looking through the reports',
            'Just a moment',
            'Whew, that is a hard question. Let me think more',
            'Almost there',
            'Almost there',
        ],
    );
});

void test('only busy and failed offer Try Again, and only replies Kita could give keep a conversation going', () => {
    const reply = (status) => ({ status, text: 'x', sources: [], voice: null });

    assert.deepEqual(
        ['answered', 'not_found', 'refused', 'busy', 'off', 'failed'].map(
            (status) => [canRetry(reply(status)), keepsTalking(reply(status))],
        ),
        [
            [false, true],
            [false, true],
            [false, true],
            [true, false],
            [false, false],
            [true, false],
        ],
    );
});

void test('the orb shows thinking while the words are written down and rests when paused', () => {
    assert.deepEqual(
        ['listening', 'transcribing', 'thinking', 'speaking', 'paused'].map(
            orbStateFor,
        ),
        ['listening', 'thinking', 'thinking', 'speaking', 'idle'],
    );
});

void test('a follow-up sends only the last answered turns', () => {
    const turn = (question, status) => ({
        id: question,
        question,
        reply: { status, text: `${question} answer`, sources: [] },
    });
    const turns = [
        turn('one', 'answered'),
        turn('two', 'answered'),
        turn('three', 'failed'),
        turn('four', 'answered'),
    ];

    assert.deepEqual(historyOf(turns, 2), [
        { question: 'two', answer: 'two answer' },
        { question: 'four', answer: 'four answer' },
    ]);
});

void test('only a well formed answer is read from the response', () => {
    assert.deepEqual(
        parseAnswer(
            '{"data":{"status":"answered","text":"Hi","sources":[{"title":"Home","url":"/"}]}}',
        ),
        {
            status: 'answered',
            text: 'Hi',
            sources: [{ title: 'Home', url: '/' }],
            voice: null,
        },
    );
    assert.deepEqual(
        parseAnswer(
            '{"data":{"status":"answered","text":"Hi.","sources":[],"voice":{"id":"ab12","parts":["Hi."]}}}',
        )?.voice,
        { id: 'ab12', parts: ['Hi.'] },
    );
    assert.equal(parseAnswer('<html>Server Error</html>'), null);
    assert.equal(
        parseAnswer('{"data":{"status":"exploded","text":"x"}}'),
        null,
    );
});

void test('an answer splits into sentences that join back into the same text, keeping amounts whole', () => {
    const text =
        'Income was ₱1.68B in FY2025. It rose 14.6% from Sto. Niño?\nKita does not rate towns.';
    const pieces = sentences(text);

    assert.deepEqual(pieces, [
        'Income was ₱1.68B in FY2025. ',
        'It rose 14.6% from Sto. ',
        'Niño?\n',
        'Kita does not rate towns.',
    ]);
    assert.equal(pieces.join(''), text);
});

void test('read aloud speaks the server parts, or the sentences of a reply written in the browser', () => {
    assert.deepEqual(
        spokenParts({
            status: 'answered',
            text: 'Income was ₱1.68B.',
            sources: [],
            voice: { id: null, parts: ['Income was 1.68 billion pesos.'] },
        }),
        ['Income was 1.68 billion pesos.'],
    );
    assert.deepEqual(
        spokenParts({
            status: 'busy',
            text: 'Kita is busy. Try again in a minute.',
            sources: [],
        }),
        ['Kita is busy.', 'Try again in a minute.'],
    );
});
