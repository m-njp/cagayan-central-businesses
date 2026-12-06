import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    dotShade,
    orbDots,
    orbScale,
} from '../../resources/js/lib/voice-orb.ts';

const dots = orbDots(0.1);
const states = ['idle', 'listening', 'thinking', 'speaking'];

void test('the orb is a disc of grid dots, symmetric about its center', () => {
    assert.ok(dots.every((dot) => dot.radius <= 1));
    assert.ok(dots.some((dot) => dot.x === 0 && dot.y === 0));
    assert.equal(dots.length, 317);
    assert.equal(
        dots.filter((dot) => dot.x > 0).length,
        dots.filter((dot) => dot.x < 0).length,
    );
});

void test('every shade stays between no ink and full ink', () => {
    for (const state of states) {
        for (const time of [0, 0.4, 3.3]) {
            for (const level of [0, 0.5, 1]) {
                assert.ok(
                    dots.every((dot) => {
                        const shade = dotShade(dot, state, time, level);

                        return shade >= 0 && shade <= 1;
                    }),
                    `${state} ${time} ${level}`,
                );
            }
        }
    }
});

void test('a louder voice inks the center deeper while listening and speaking', () => {
    const center = dots.find((dot) => dot.radius === 0);

    for (const state of ['listening', 'speaking']) {
        assert.ok(
            dotShade(center, state, 1, 0.8) > dotShade(center, state, 1, 0.1),
        );
        assert.ok(orbScale(state, 1, 0.8) > orbScale(state, 1, 0));
    }
});

void test('thinking turns a dark sweep around the disc, ignoring the voice level', () => {
    const edge = dots.filter((dot) => Math.abs(dot.radius - 0.9) < 0.06);
    const darkest = (time) =>
        edge.reduce((best, dot) =>
            dotShade(dot, 'thinking', time, 0) >
            dotShade(best, 'thinking', time, 0)
                ? dot
                : best,
        ).angle;

    assert.notEqual(darkest(0), darkest(0.5));
    assert.equal(
        dotShade(edge[0], 'thinking', 1, 0),
        dotShade(edge[0], 'thinking', 1, 1),
    );
    assert.equal(orbScale('thinking', 2, 1), 1);
});
