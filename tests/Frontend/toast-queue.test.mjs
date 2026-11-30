import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    emptyToastState,
    parseFlashToast,
    toastReducer,
} from '../../resources/js/lib/toast-queue.ts';

const receive = (state, id, now = 0) =>
    toastReducer(state, {
        type: 'receive',
        toast: { id, type: 'success', message: 'Saved.' },
        now,
    });

void test('the fifth incoming toast evicts the oldest while the expanded stack stays open', () => {
    let state = ['A', 'B', 'C', 'D'].reduce(
        (current, id) => receive(current, id),
        emptyToastState,
    );
    state = toastReducer(state, { type: 'expand', expanded: true, now: 1000 });
    assert.deepEqual(
        state.items.map(({ id }) => id),
        ['A', 'B', 'C', 'D'],
    );
    state = receive(state, 'E', 2000);
    assert.deepEqual(
        state.items.map(({ id }) => id),
        ['B', 'C', 'D', 'E'],
    );
    assert.equal(state.expanded, true);
    assert.equal(state.deadline, null);
});

void test('only event IDs deduplicate messages, even after eviction', () => {
    const first = receive(emptyToastState, 'A');
    assert.equal(receive(first, 'A', 1000), first);
    const second = receive(first, 'B', 1000);
    assert.equal(second.items.length, 2);
    assert.equal(second.deadline, 7000);

    const evicted = ['C', 'D', 'E'].reduce(
        (current, id) => receive(current, id),
        second,
    );
    assert.deepEqual(
        evicted.items.map(({ id }) => id),
        ['B', 'C', 'D', 'E'],
    );
    assert.equal(evicted.announcement?.id, 'E');
    assert.equal(receive(evicted, 'A', 2000), evicted);
});

void test('overlapping pauses preserve the remaining time before fading into the count', () => {
    let state = receive(emptyToastState, 'A');
    const pause = (reason, active, now) => {
        state = toastReducer(state, { type: 'pause', reason, active, now });
    };
    pause('hover', true, 2500);
    pause('focus', true, 3500);
    pause('hidden', true, 4500);
    pause('focus', false, 5000);
    pause('hover', false, 5500);
    assert.equal(state.deadline, null);
    assert.equal(state.remaining, 3500);
    pause('hidden', false, 8000);
    state = toastReducer(state, { type: 'expand', expanded: true, now: 9000 });
    assert.equal(state.remaining, 2500);
    state = toastReducer(state, {
        type: 'expand',
        expanded: false,
        now: 15000,
    });
    assert.equal(state.deadline, 17500);
    state = toastReducer(state, { type: 'elapsed', now: 17500 });
    assert.equal(state.remaining, 0);
    assert.equal(state.items.length, 1);
});

void test('clearing the session discards visible items, announcements, and expired history', () => {
    const cleared = toastReducer(receive(emptyToastState, 'A'), {
        type: 'clear',
    });
    assert.deepEqual(cleared.items, []);
    assert.equal(cleared.deadline, null);
    assert.equal(cleared.announcement, null);
    assert.equal(receive(cleared, 'A').items.length, 1);
});

void test('flash parsing accepts only identified messages with a known severity', () => {
    const valid = { id: 'abc', message: 'Saved.', type: 'success' };
    assert.deepEqual(parseFlashToast(valid), valid);
    assert.equal(parseFlashToast({ ...valid, type: 'constructor' }), null);
    assert.equal(parseFlashToast({ ...valid, id: '' }), null);
});

void test('a session change clears the hover pause from the old stack', () => {
    const first = toastReducer(receive(emptyToastState, 'A'), {
        type: 'pause',
        reason: 'hover',
        active: true,
        now: 10,
    });
    const cleared = toastReducer(first, { type: 'clear' });
    assert.equal(receive(cleared, 'B', 50).deadline, 6050);
});
