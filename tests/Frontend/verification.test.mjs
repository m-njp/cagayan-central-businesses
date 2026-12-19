import assert from 'node:assert/strict';
import { test } from 'node:test';
import { checkedLabel } from '../../resources/js/lib/verification.ts';

const sources = {
    a: { verification: 'person' },
    b: { verification: 'corroborated' },
    c: { verification: 'automatic' },
    d: { verification: null },
};

void test('an amount says how its one figure was checked', () => {
    assert.equal(checkedLabel(sources, ['a']), 'Checked by a person');
    assert.equal(checkedLabel(sources, ['b']), 'Two COA reports agree');
    assert.equal(checkedLabel(sources, ['c']), 'Checked automatically');
});

void test('a total says when any figure behind it was checked automatically', () => {
    assert.equal(
        checkedLabel(sources, ['a', 'b', 'c']),
        'Includes figures checked automatically',
    );
    assert.equal(
        checkedLabel(sources, ['a', 'b']),
        'Checked by a person or by two COA reports',
    );
    assert.equal(checkedLabel(sources, ['c', 'c']), 'Checked automatically');
});

void test('an amount whose method is unknown says nothing rather than guess', () => {
    assert.equal(checkedLabel(sources, []), null);
    assert.equal(checkedLabel(sources, undefined), null);
    assert.equal(checkedLabel(sources, ['a', 'd']), null);
    assert.equal(checkedLabel(sources, ['missing']), null);
});
