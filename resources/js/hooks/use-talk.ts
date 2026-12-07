import { useEffect, useRef, useState } from 'react';
import { useSpeech } from '@/hooks/use-speech';
import { useVoiceRecorder } from '@/hooks/use-voice-recorder';
import type { AskKitaSettings, AskTurn, TalkState } from '@/lib/ask-kita';
import { keepsTalking } from '@/lib/ask-kita';

type Ask = (
    question: string,
    options?: { spoken?: boolean },
) => Promise<AskTurn | null>;

// Talk With Kita's turn loop: listen until 2 seconds of quiet, write it down, ask for a short spoken answer, play it
// in Kita's voice, then listen again. A reply Kita cannot give, silence or a failure pauses it with the reason.
// start() must run from a tap, so the browser lets Kita's voice play later.
export function useTalk({
    settings,
    ask,
    apiError = null,
}: {
    settings: AskKitaSettings;
    ask: Ask;
    apiError?: string | null;
}) {
    const mic = useRef(0);
    const recorder = useVoiceRecorder({
        maxSeconds: settings.recordMaxSeconds,
        silenceSeconds: settings.silenceSeconds,
        onLevel: (level) => {
            mic.current = level;
        },
    });
    const speech = useSpeech(settings.speechRate);
    const [phase, setPhase] = useState<TalkState>('paused');
    const [heard, setHeard] = useState<string | null>(null);
    const [turn, setTurn] = useState<AskTurn | null>(null);
    const active = useRef(false);

    useEffect(
        () => () => {
            active.current = false;
        },
        [],
    );

    const halt = () => {
        active.current = false;
        setPhase('paused');
    };

    const loop = async () => {
        while (active.current) {
            setPhase('listening');
            const words = await recorder.listen();
            if (!active.current) return;
            if (words === null) return halt();

            setHeard(words);
            setTurn(null);
            setPhase('thinking');
            const next = await ask(words, { spoken: true });
            if (!active.current) return;
            if (next === null) return halt();

            setTurn(next);
            setPhase('speaking');
            await speech.speak(next.id, next.reply);
            if (!active.current) return;
            if (!keepsTalking(next.reply)) return halt();
        }
    };

    const start = () => {
        speech.unlock();
        if (active.current) return;

        active.current = true;
        recorder.clearError();
        void loop();
    };

    const pause = () => {
        active.current = false;
        recorder.cancel();
        speech.stop();
        setPhase('paused');
    };

    const state: TalkState =
        phase === 'listening' && recorder.state === 'transcribing'
            ? 'transcribing'
            : phase;

    // A tap on the orb: while Kita speaks it stops her and listens, while listening it ends the turn now, and when
    // paused it starts again.
    const tap = () => {
        if (state === 'speaking') speech.stop();
        else if (state === 'listening') recorder.stop();
        else if (state === 'paused') start();
    };

    const level = () =>
        state === 'listening'
            ? mic.current
            : state === 'speaking'
              ? speech.level()
              : 0;

    return {
        state,
        heard,
        turn,
        caption: speech.caption,
        notice: apiError ?? recorder.error,
        supported: recorder.supported,
        start,
        pause,
        tap,
        level,
    };
}

export type Talk = ReturnType<typeof useTalk>;
