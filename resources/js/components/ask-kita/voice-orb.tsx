import { useEffect, useRef } from 'react';
import { prefersReducedMotion } from '@/hooks/use-spring';
import { DOT_RADIUS, DOT_STEP } from '@/lib/halftone';
import type { OrbState } from '@/lib/voice-orb';
import { dotShade, orbDots, orbScale } from '@/lib/voice-orb';

const STEP = 0.1;
const DOTS = orbDots(STEP);
// The map's dot to spacing ratio, so the orb reads as the same halftone.
const DOT_SHARE = DOT_RADIUS / DOT_STEP;

// Talk With Kita's halftone orb on a canvas. The ink is the element's text color (a token class), with depth from
// lib/voice-orb.ts. level() is read every frame. Reduced motion draws one still frame per state.
export function VoiceOrb({
    state,
    level,
    size,
}: {
    state: OrbState;
    level: () => number;
    size: number;
}) {
    const canvas = useRef<HTMLCanvasElement>(null);
    const latest = useRef({ state, level });

    useEffect(() => {
        latest.current = { state, level };
    });

    useEffect(() => {
        const element = canvas.current;
        const context = element?.getContext('2d');
        if (!element || !context) return;

        const ratio = window.devicePixelRatio || 1;
        element.width = size * ratio;
        element.height = size * ratio;
        context.scale(ratio, ratio);
        const still = prefersReducedMotion();
        const started = performance.now();
        const ink = getComputedStyle(element).color;
        let smooth = 0;
        let frame = 0;

        const draw = (now: number) => {
            const { state: current, level: read } = latest.current;
            const time = still ? 0 : (now - started) / 1000;
            smooth += ((still ? 0 : read()) - smooth) * 0.25;
            const half = size / 2;
            const reach = (half / (1 + 0.1)) * orbScale(current, time, smooth);
            const dot = DOT_SHARE * STEP * reach;

            context.clearRect(0, 0, size, size);
            context.fillStyle = ink;

            for (const point of DOTS) {
                context.globalAlpha = dotShade(point, current, time, smooth);
                context.beginPath();
                context.arc(
                    half + point.x * reach,
                    half + point.y * reach,
                    dot,
                    0,
                    Math.PI * 2,
                );
                context.fill();
            }

            if (!still) frame = requestAnimationFrame(draw);
        };

        frame = requestAnimationFrame(draw);

        return () => cancelAnimationFrame(frame);
    }, [size, state]);

    return (
        <canvas
            ref={canvas}
            aria-hidden="true"
            className="text-primary"
            style={{ width: size, height: size }}
        />
    );
}
