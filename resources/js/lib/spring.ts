// A damped spring solved exactly, so the motion is the same at any frame rate (design.md, "Springs"). Ask Kita alone
// may overshoot: `pop` passes its target by about 6% and settles in under half a second; `settle` never passes it.

export type SpringConfig = { stiffness: number; damping: number };

export type SpringState = { position: number; velocity: number };

export const SPRINGS = {
    pop: { stiffness: 560, damping: 31 },
    settle: { stiffness: 560, damping: 48 },
} as const satisfies Record<string, SpringConfig>;

// Advances the spring by `seconds` towards `target`, keeping its velocity, so a new target mid-motion never jumps.
export function stepSpring(
    state: SpringState,
    target: number,
    { stiffness, damping }: SpringConfig,
    seconds: number,
): SpringState {
    const omega = Math.sqrt(stiffness);
    const zeta = damping / (2 * omega);
    const offset = state.position - target;
    const velocity = state.velocity;
    const t = Math.max(0, seconds);

    if (zeta < 1) {
        const omegaD = omega * Math.sqrt(1 - zeta * zeta);
        const decay = Math.exp(-zeta * omega * t);
        const sine = Math.sin(omegaD * t);
        const cosine = Math.cos(omegaD * t);
        const b = (velocity + zeta * omega * offset) / omegaD;

        return {
            position: target + decay * (offset * cosine + b * sine),
            velocity:
                decay *
                ((b * omegaD - zeta * omega * offset) * cosine -
                    (offset * omegaD + zeta * omega * b) * sine),
        };
    }

    if (zeta === 1) {
        const decay = Math.exp(-omega * t);
        const b = velocity + omega * offset;

        return {
            position: target + decay * (offset + b * t),
            velocity: decay * (velocity - omega * t * b),
        };
    }

    const root = omega * Math.sqrt(zeta * zeta - 1);
    const fast = -zeta * omega - root;
    const slow = -zeta * omega + root;
    const a = (velocity - slow * offset) / (fast - slow);
    const c = offset - a;

    return {
        position: target + a * Math.exp(fast * t) + c * Math.exp(slow * t),
        velocity: a * fast * Math.exp(fast * t) + c * slow * Math.exp(slow * t),
    };
}

// Close enough to stop drawing frames, for values on a 0 to 1 scale.
export function isAtRest(
    state: SpringState,
    target: number,
    precision = 0.001,
): boolean {
    return (
        Math.abs(state.position - target) < precision &&
        Math.abs(state.velocity) < precision * 50
    );
}
