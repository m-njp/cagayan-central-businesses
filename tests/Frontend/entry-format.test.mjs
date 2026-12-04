import assert from 'node:assert/strict';
import { test } from 'node:test';
import { formatEntry, plainEntry } from '../../resources/js/lib/format.ts';

void test('an entry reads grouped outside its field, amounts with two decimals', () => {
    assert.equal(formatEntry('312698', 'decimal'), '312,698.00');
    assert.equal(formatEntry('-1234.5', 'decimal'), '-1,234.50');
    assert.equal(formatEntry('46000', 'numeric'), '46,000');
});

void test('a pasted amount loses its peso sign, separators and spaces', () => {
    assert.equal(plainEntry('₱ 312,698.00'), '312698.00');
    assert.equal(formatEntry('₱ 312,698.00', 'decimal'), '312,698.00');
});

void test('an entry that is not a valid amount or count stays as typed, so its error shows', () => {
    assert.equal(formatEntry('12a', 'decimal'), '12a');
    assert.equal(formatEntry('1.005', 'decimal'), '1.005');
    assert.equal(formatEntry('1.5', 'numeric'), '1.5');
    assert.equal(formatEntry('', 'decimal'), '');
});
