import { useEffect, useLayoutEffect, useRef } from 'react';
import type { SpringConfig, SpringState } from '@/lib/spring';
import { SPRINGS, isAtRest, stepSpring } from '@/lib/spring';

export function prefersReducedMotion(): boolean {
    return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

// Moves a value towards `target` on a spring and hands each frame to `draw`, which writes styles straight to an element,
// so React never re-renders per frame. A new target keeps the current velocity. Reduced motion jumps to the target.
export function useSpring(
    target: number,
    draw: (value: number) => void,
    {
        from = target,
        config = SPRINGS.pop,
        onRest,
    }: {
        from?: number;
        config?: SpringConfig;
        onRest?: (value: number) => void;
    } = {},
) {
    const state = useRef<SpringState>({ position: from, velocity: 0 });
    const latest = useRef({ draw, onRest, config });

    useLayoutEffect(() => {
        latest.current = { draw, onRest, config };
    });

    // Draw the starting value before the first paint, so nothing flashes at its end position.
    useLayoutEffect(() => {
        latest.current.draw(state.current.position);
    }, []);

    useEffect(() => {
        if (prefersReducedMotion()) {
            state.current = { position: target, velocity: 0 };
            latest.current.draw(target);
            latest.current.onRest?.(target);

            return;
        }

        let frame = 0;
        let last = performance.now();

        const tick = (now: number) => {
            // A hidden tab pauses frames; cap the step so the spring resumes instead of jumping.
            const seconds = Math.min((now - last) / 1000, 1 / 15);
            last = now;
            state.current = stepSpring(
                state.current,
                target,
                latest.current.config,
                seconds,
            );

            if (isAtRest(state.current, target)) {
                state.current = { position: target, velocity: 0 };
                latest.current.draw(target);
                latest.current.onRest?.(target);

                return;
            }

            latest.current.draw(state.current.position);
            frame = requestAnimationFrame(tick);
        };

        frame = requestAnimationFrame(tick);

        return () => cancelAnimationFrame(frame);
    }, [target]);
}
