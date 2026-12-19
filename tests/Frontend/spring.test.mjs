import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    SPRINGS,
    isAtRest,
    stepSpring,
} from '../../resources/js/lib/spring.ts';

function run(config, frames, fps, from = { position: 0, velocity: 0 }) {
    let state = from;
    let peak = state.position;
    for (let frame = 0; frame < frames; frame++) {
        state = stepSpring(state, 1, config, 1 / fps);
        peak = Math.max(peak, state.position);
    }
    return { state, peak };
}

void test('pop overshoots slightly and settles within half a second', () => {
    const { peak } = run(SPRINGS.pop, 120, 120);
    const settled = run(SPRINGS.pop, 54, 120).state;

    assert.ok(peak > 1.03 && peak <= 1.08, `peak ${peak}`);
    assert.ok(isAtRest(settled, 1), `after 450 ms ${settled.position}`);
});

void test('settle reaches its target without passing it', () => {
    const { state, peak } = run(SPRINGS.settle, 120, 120);

    assert.ok(peak <= 1, `peak ${peak}`);
    assert.ok(isAtRest(state, 1));
});

void test('the motion is the same at 30 and 120 frames a second', () => {
    const slow = run(SPRINGS.pop, 6, 30).state;
    const fast = run(SPRINGS.pop, 24, 120).state;

    assert.ok(Math.abs(slow.position - fast.position) < 1e-9);
    assert.ok(Math.abs(slow.velocity - fast.velocity) < 1e-9);
});

void test('a new target mid-motion keeps the current velocity', () => {
    const moving = run(SPRINGS.pop, 6, 120).state;
    const reversed = stepSpring(moving, 0, SPRINGS.settle, 0);

    assert.ok(moving.velocity > 0);
    assert.ok(Math.abs(reversed.position - moving.position) < 1e-12);
    assert.ok(Math.abs(reversed.velocity - moving.velocity) < 1e-12);
});
