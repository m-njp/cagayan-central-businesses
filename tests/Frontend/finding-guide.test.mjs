import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import {
    FINDINGS,
    UPLOAD_REFUSALS,
} from '../../resources/js/lib/finding-guide.ts';

// Every finding kind the parser can raise, with its family, read from its one catalogue.
const parserFamilies = new Map(
    [
        ...readFileSync(
            new URL('../../tools/coa/parsing/models.py', import.meta.url),
            'utf8',
        ).matchAll(/^\s+"(\w+)": \("(\w+)", "(?:error|warning|info)"\),\r?$/gm),
    ].map((match) => [match[1], match[2]]),
);
const parserKinds = [...parserFamilies.keys()];

// Words a resident should not need: the guide's checks and effect may use them, the plain sentence may not.
const jargon = [
    'increase (decrease)',
    'prior-year',
    'prior year',
    'restated',
    'restatement',
    'column',
    'sign-off',
    'signed off',
    'catalog',
    'parser',
    'extraction',
];
const staffSteps = /(?:^|\.\s+)(?:Enter|Confirm|Check|Read|Review)\b/;

await test('every kind the parser raises has a plain sentence', () => {
    const guided = new Set(FINDINGS.map((entry) => entry.kind));

    assert.ok(parserKinds.length > 40);
    assert.deepEqual(
        parserKinds.filter((kind) => !guided.has(kind)),
        [],
    );
    for (const { kind, family } of FINDINGS) {
        if (parserFamilies.has(kind)) {
            assert.equal(family, parserFamilies.get(kind), `${kind} family`);
        }
    }
});

await test('a reviewer step is given exactly for the findings a person may confirm on the page', () => {
    const personConfirms = [
        ...readFileSync(
            new URL(
                '../../app/Services/FinanceReportIssues.php',
                import.meta.url,
            ),
            'utf8',
        )
            .match(/PERSON_CONFIRMS = \[([^\]]*)\]/)[1]
            .matchAll(/'(\w+)'/g),
    ].map((match) => match[1]);

    assert.ok(personConfirms.length > 0);
    assert.deepEqual(
        FINDINGS.filter((entry) => entry.reviewerStep)
            .map((entry) => entry.kind)
            .sort(),
        [...personConfirms].sort(),
    );
    for (const { kind, reviewerStep } of FINDINGS.filter(
        (entry) => entry.reviewerStep,
    )) {
        assert.match(reviewerStep, /^[A-Z]/, `${kind} starts in sentence case`);
        assert.doesNotMatch(reviewerStep, /[–—·]| - /, `${kind} uses a dash`);
    }
});

await test('plain sentences are short, everyday and free of staff steps', () => {
    for (const { kind, plain } of FINDINGS) {
        const lower = plain.toLowerCase();

        assert.ok(plain.split(/\s+/).length <= 25, `${kind} is too long`);
        assert.match(plain, /^[A-Z"']/, `${kind} starts in sentence case`);
        assert.doesNotMatch(
            plain,
            /[–—·]| - /,
            `${kind} uses a dash or middot`,
        );
        assert.doesNotMatch(
            plain,
            staffSteps,
            `${kind} tells staff what to do`,
        );
        for (const term of jargon) {
            assert.ok(!lower.includes(term), `${kind} uses "${term}"`);
        }
    }
});

void test('every refusal left out of Report Differences keeps a file out entirely', () => {
    const admission = new Set(
        readFileSync(
            new URL('../../tools/coa/parsing/models.py', import.meta.url),
            'utf8',
        )
            .match(/ADMISSION_ERROR_KINDS = frozenset\(\s*\{([^}]*)\}/)[1]
            .match(/"(\w+)"/g)
            .map((kind) => kind.slice(1, -1)),
    );
    const guided = new Set(FINDINGS.map(({ kind }) => kind));

    for (const kind of UPLOAD_REFUSALS) {
        assert.ok(admission.has(kind), `${kind} is not an admission refusal`);
        assert.ok(guided.has(kind), `${kind} has no guide entry`);
    }
});
