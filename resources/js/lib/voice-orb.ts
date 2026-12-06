// The Talk With Kita voice orb (design.md, "Ask Kita"): a disc of same-size halftone dots whose ink depth follows the
// conversation and the live voice level. Pure, so it is tested without a browser.

export type OrbState = 'idle' | 'listening' | 'thinking' | 'speaking';

export type OrbDot = { x: number; y: number; radius: number; angle: number };

// Grid points inside the unit disc, `step` apart, like the map's halftone grid.
export function orbDots(step: number): OrbDot[] {
    const dots: OrbDot[] = [];
    const reach = Math.floor(1 / step);

    for (let row = -reach; row <= reach; row += 1) {
        for (let column = -reach; column <= reach; column += 1) {
            const x = column * step;
            const y = row * step;
            const radius = Math.hypot(x, y);

            if (radius <= 1) {
                dots.push({ x, y, radius, angle: Math.atan2(y, x) });
            }
        }
    }

    return dots;
}

const clamp = (value: number) => Math.min(1, Math.max(0, value));

// Ink depth of one dot, 0 to 1, at `time` seconds with a voice `level` of 0 to 1. Idle breathes slowly, listening sends
// rings out with the visitor's voice, thinking turns a sweep around the disc, speaking pulses from the center with
// Kita's voice.
export function dotShade(
    dot: OrbDot,
    state: OrbState,
    time: number,
    level: number,
): number {
    switch (state) {
        case 'idle':
            return clamp(0.3 + 0.12 * Math.sin(time * 1.4 - dot.radius * 3));
        case 'listening':
            return clamp(
                0.25 +
                    0.15 * Math.sin(dot.radius * 14 - time * 6) +
                    level * (1 - dot.radius * 0.5),
            );
        case 'thinking': {
            const gap = Math.abs(
                ((((dot.angle - time * 3) % (2 * Math.PI)) + 3 * Math.PI) %
                    (2 * Math.PI)) -
                    Math.PI,
            );

            return clamp(0.2 + 0.7 * (gap / Math.PI) ** 3);
        }
        case 'speaking':
            return clamp(
                0.3 +
                    level * (1.1 - dot.radius) +
                    0.1 * Math.sin(dot.radius * 10 - time * 8),
            );
    }
}

// The whole disc swells a little with the voice and breathes when idle.
export function orbScale(state: OrbState, time: number, level: number): number {
    if (state === 'idle') return 1 + 0.02 * Math.sin(time * 1.4);

    return state === 'thinking' ? 1 : 1 + 0.08 * level;
}
