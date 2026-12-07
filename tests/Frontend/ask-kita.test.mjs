import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    blocks,
    canRetry,
    keepsTalking,
    orbStateFor,
    parseAnswer,
    sentences,
    spokenParts,
    tableToTsv,
    threadOf,
    waitStep,
} from '../../resources/js/lib/ask-kita.ts';

void test('the wait line warms up as the answer takes longer', () => {
    assert.deepEqual(
        [0, 3.9, 4, 9, 16, 40].map((seconds) => waitStep(seconds).line),
        [
            'Looking through the data',
            'Looking through the data',
            'Just a moment',
            'Checking the numbers carefully',
            'Almost there',
            'Almost there',
        ],
    );
});

void test('only busy and failed offer Try Again, and only replies Kita could give keep a conversation going', () => {
    const reply = (status) => ({ status, text: 'x', sources: [], voice: null });

    assert.deepEqual(
        [
            'answered',
            'clarify',
            'not_found',
            'refused',
            'busy',
            'off',
            'failed',
        ].map((status) => [
            canRetry(reply(status)),
            keepsTalking(reply(status)),
        ]),
        [
            [false, true],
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

void test('a follow-up sends the latest sealed thread, and a retry the one before the retried turn', () => {
    const turn = (id, thread) => ({
        id,
        question: id,
        reply: { status: 'answered', text: 'x', sources: [], thread },
    });
    const turns = [
        turn('one', 'sealed-1'),
        turn('two', 'sealed-2'),
        turn('three', null),
    ];

    assert.equal(threadOf(turns), 'sealed-2');
    assert.equal(threadOf(turns, 'two'), 'sealed-1');
    assert.equal(threadOf(turns, 'one'), null);
    assert.equal(threadOf([]), null);
});

void test('an answer reads as paragraphs, bullets and steps with bold, and nothing else is markup', () => {
    assert.deepEqual(
        blocks(
            [
                'Income was **₱1.33 billion** in FY2025.',
                '',
                '- Up **₱20 million**',
                '- Down 2.1%',
                '1. Open Economy',
                '2. Pick a town',
                '<b>x</b> # not a heading',
            ].join('\n'),
        ),
        [
            {
                kind: 'paragraph',
                spans: [
                    { text: 'Income was ', bold: false },
                    { text: '₱1.33 billion', bold: true },
                    { text: ' in FY2025.', bold: false },
                ],
            },
            {
                kind: 'bullets',
                items: [
                    [
                        { text: 'Up ', bold: false },
                        { text: '₱20 million', bold: true },
                    ],
                    [{ text: 'Down 2.1%', bold: false }],
                ],
            },
            {
                kind: 'steps',
                items: [
                    [{ text: 'Open Economy', bold: false }],
                    [{ text: 'Pick a town', bold: false }],
                ],
            },
            {
                kind: 'paragraph',
                spans: [{ text: '<b>x</b> # not a heading', bold: false }],
            },
        ],
    );
});

void test('only a well formed answer is read from the response', () => {
    assert.deepEqual(
        parseAnswer(
            '{"data":{"status":"answered","text":"Hi","sources":[{"title":"Tuguegarao FY2024 COA Report","url":"/finance-sources/1#page=2"}],"links":[{"title":"See Word Cloud on Home","url":"/#wish-cloud"}]}}',
        ),
        {
            status: 'answered',
            text: 'Hi',
            sources: [
                {
                    title: 'Tuguegarao FY2024 COA Report',
                    url: '/finance-sources/1#page=2',
                },
            ],
            links: [{ title: 'See Word Cloud on Home', url: '/#wish-cloud' }],
            voice: null,
            tables: [],
            offers: [],
            thread: null,
        },
    );
    assert.deepEqual(
        parseAnswer(
            '{"data":{"status":"clarify","text":"Rank by what?","sources":[],"offers":[{"label":"Highest Income","question":"Which town has the highest income?"},{"label":"Broken"},"Lowest Income"],"thread":"sealed"}}',
        ),
        {
            status: 'clarify',
            text: 'Rank by what?',
            sources: [],
            links: [],
            voice: null,
            tables: [],
            offers: [
                {
                    label: 'Highest Income',
                    question: 'Which town has the highest income?',
                },
            ],
            thread: 'sealed',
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

void test('tableToTsv exports ranked tables cleanly with Sum of Reporting Towns unranked', () => {
    assert.equal(
        tableToTsv({
            title: 'Income by Town',
            columns: [{ label: 'FY2024', unit: 'peso' }],
            rows: [
                {
                    label: 'Tuguegarao City',
                    cells: [
                        {
                            value: '1465000000.00',
                            change: null,
                            percentChange: null,
                        },
                    ],
                },
                {
                    label: 'Sum of Reporting Towns',
                    cells: [null],
                },
            ],
            exact: false,
            note: null,
            ranked: true,
        }),
        'Rank\tItem\tFY2024\n1\tTuguegarao City\t1465000000.00\n\tSum of Reporting Towns\tN/A',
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
    assert.deepEqual(
        spokenParts({
            status: 'failed',
            text: 'It was **high**.\n- Up a lot',
            sources: [],
        }),
        ['It was high.', 'Up a lot'],
    );
});
