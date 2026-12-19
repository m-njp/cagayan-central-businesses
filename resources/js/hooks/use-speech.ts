import { useEffect, useRef, useState } from 'react';
import { spokenParts } from '@/lib/ask-kita';
import type { AskReply } from '@/lib/ask-kita';
import { show as showSpokenAnswer } from '@/routes/public/spoken-answers';

// A 44-byte silent WAV. Playing it from the Talk With Kita tap lets the browser play Kita's voice later without a tap.
const SILENCE =
    'data:audio/wav;base64,UklGRiQAAABXQVZFZm10IBAAAAABAAEARKwAAIhYAQACABAAZGF0YQAAAAA=';

// A Philippine English voice reads Taglish best; any English voice is the fallback, then the browser's default.
function philippineVoice(): SpeechSynthesisVoice | null {
    const voices = window.speechSynthesis.getVoices();

    return (
        voices.find((voice) => voice.lang === 'en-PH') ??
        voices.find((voice) => voice.lang.startsWith('fil')) ??
        voices.find((voice) => voice.lang.startsWith('en')) ??
        null
    );
}

type Player = {
    audio: HTMLAudioElement;
    analyser: AnalyserNode | null;
    context: AudioContext | null;
};

// Resolves when the part has played to the end or onStop is called, and rejects when it cannot play.
function play(
    audio: HTMLAudioElement,
    src: string,
    rate: number,
    onStop: (stop: () => void) => void,
) {
    return new Promise<void>((resolve, reject) => {
        onStop(resolve);
        audio.onended = () => resolve();
        audio.onerror = () => reject(new Error('part'));
        audio.src = src;
        audio.preservesPitch = true;
        audio.playbackRate = rate;
        audio.play().catch(reject);
    });
}

function utter(text: string, rate: number, onStop: (stop: () => void) => void) {
    return new Promise<void>((resolve) => {
        onStop(resolve);
        const utterance = new SpeechSynthesisUtterance(text);
        utterance.voice = philippineVoice();
        utterance.lang = utterance.voice?.lang ?? 'en-PH';
        utterance.rate = rate;
        utterance.onend = () => resolve();
        utterance.onerror = () => resolve();
        window.speechSynthesis.speak(utterance);
    });
}

// Kita's voice for Talk With Kita (D52). Every part of an answer is fetched from the server at once as WAV, then played
// in order through one audio element at the configured rate, keeping the pitch. The browser's speechSynthesis reads replies
// with no server voice and every part from the first that fails. level() is Kita's loudness for the voice orb.
export function useSpeech(rate: number) {
    const [speakingId, setSpeakingId] = useState<string | null>(null);
    const [caption, setCaption] = useState<string | null>(null);
    const player = useRef<Player | null>(null);
    const run = useRef(0);
    const loads = useRef<AbortController | null>(null);
    const samples = useRef<Uint8Array<ArrayBuffer> | null>(null);
    // Pausing fires no event, so stopping ends the part's wait here.
    const endPart = useRef<() => void>(() => {});
    const onStop = (stop: () => void) => {
        endPart.current = stop;
    };

    const silence = () => {
        run.current += 1;
        endPart.current();
        loads.current?.abort();
        player.current?.audio.pause();
        if ('speechSynthesis' in window) window.speechSynthesis.cancel();
    };

    useEffect(
        () => () => {
            silence();
            void player.current?.context?.close();
        },
        [],
    );

    // Call from a tap. Creates the one audio element and routes it through an analyser for the orb.
    const unlock = (): Player => {
        if (!player.current) {
            const audio = new Audio();
            let context: AudioContext | null = null;
            let analyser: AnalyserNode | null = null;

            try {
                context = new AudioContext();
                analyser = context.createAnalyser();
                analyser.fftSize = 512;
                context.createMediaElementSource(audio).connect(analyser);
                analyser.connect(context.destination);
            } catch {
                context = null;
                analyser = null;
            }

            player.current = { audio, analyser, context };
            audio.src = SILENCE;
            void audio.play().catch(() => {});
        }

        void player.current.context?.resume();

        return player.current;
    };

    const level = (): number => {
        const analyser = player.current?.analyser;
        if (!analyser) return 0;

        samples.current ??= new Uint8Array(analyser.fftSize);
        analyser.getByteTimeDomainData(samples.current);
        let sum = 0;

        for (const sample of samples.current) {
            sum += ((sample - 128) / 128) ** 2;
        }

        return Math.min(1, Math.sqrt(sum / samples.current.length) * 4);
    };

    // Resolves when the reading ends or is stopped.
    const speak = async (id: string, reply: AskReply) => {
        silence();
        const token = run.current;
        const { audio } = unlock();
        const parts = spokenParts(reply);
        const voiceId = reply.voice?.id ?? null;
        const controller = new AbortController();
        loads.current = controller;
        setSpeakingId(id);

        const blobs =
            voiceId === null
                ? []
                : parts.map((_, part) =>
                      fetch(
                          showSpokenAnswer({ spokenAnswer: voiceId, part }).url,
                          { signal: controller.signal },
                      ).then((response) =>
                          response.ok
                              ? response.blob()
                              : Promise.reject(new Error('part')),
                      ),
                  );
        blobs.forEach((blob) => blob.catch(() => {}));
        let index = 0;

        for (; index < blobs.length; index += 1) {
            if (token !== run.current) return;

            try {
                const url = URL.createObjectURL(await blobs[index]);
                setCaption(parts[index]);

                try {
                    await play(audio, url, rate, onStop);
                } finally {
                    URL.revokeObjectURL(url);
                }
            } catch {
                break;
            }
        }

        for (
            ;
            index < parts.length && 'speechSynthesis' in window;
            index += 1
        ) {
            if (token !== run.current) return;

            setCaption(parts[index]);
            await utter(parts[index], rate, onStop);
        }

        if (token === run.current) {
            setSpeakingId(null);
            setCaption(null);
        }
    };

    const stop = () => {
        silence();
        setSpeakingId(null);
        setCaption(null);
    };

    return { speakingId, caption, unlock, level, speak, stop };
}
