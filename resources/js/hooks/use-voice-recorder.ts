import { http } from '@inertiajs/react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { BUSY_TEXT } from '@/lib/ask-kita';
import { store as storeTranscription } from '@/routes/public/transcriptions';

export type RecorderState = 'idle' | 'listening' | 'transcribing';

// Loudness (root mean square of the waveform, 0 to 1) above which the meter counts the sound as speech.
const SPEECH_LEVEL = 0.02;
const FORMATS = [
    'audio/webm;codecs=opus',
    'audio/webm',
    'audio/mp4',
    'audio/ogg;codecs=opus',
];
const never = () => () => {};

function voiceSupported(): boolean {
    return (
        window.isSecureContext &&
        typeof navigator.mediaDevices?.getUserMedia === 'function' &&
        typeof MediaRecorder !== 'undefined'
    );
}

type Recording = { audio: Blob; heard: boolean };

// Records until silenceSeconds of quiet after the first words, stop(), or maxSeconds, while handing the loudness to
// onLevel every frame. The quiet before the first words does not count, so a slow start is not cut off.
function record(
    stream: MediaStream,
    limits: { maxSeconds: number; silenceSeconds: number },
    onLevel: (level: number) => void,
    onStopReady: (stop: () => void) => void,
): Promise<Recording> {
    return new Promise((resolve) => {
        const format = FORMATS.find((type) =>
            MediaRecorder.isTypeSupported(type),
        );
        const recorder = new MediaRecorder(
            stream,
            format ? { mimeType: format } : undefined,
        );
        const context = new AudioContext();
        const analyser = context.createAnalyser();
        analyser.fftSize = 1024;
        context.createMediaStreamSource(stream).connect(analyser);
        const samples = new Float32Array(analyser.fftSize);
        const chunks: Blob[] = [];
        const started = performance.now();
        let quietSince = started;
        let heard = false;
        let frame = 0;

        const finish = () => {
            if (recorder.state !== 'inactive') recorder.stop();
        };

        recorder.ondataavailable = (event) => chunks.push(event.data);
        recorder.onstop = () => {
            cancelAnimationFrame(frame);
            void context.close();
            onLevel(0);
            resolve({
                audio: new Blob(chunks, { type: recorder.mimeType }),
                heard,
            });
        };

        const tick = (now: number) => {
            analyser.getFloatTimeDomainData(samples);
            const level = Math.sqrt(
                samples.reduce((sum, sample) => sum + sample * sample, 0) /
                    samples.length,
            );
            onLevel(Math.min(1, level * 8));

            if (level > SPEECH_LEVEL) {
                heard = true;
                quietSince = now;
            }

            if (
                (heard && now - quietSince > limits.silenceSeconds * 1000) ||
                now - started > limits.maxSeconds * 1000
            ) {
                finish();

                return;
            }

            frame = requestAnimationFrame(tick);
        };

        onStopReady(finish);
        recorder.start();
        frame = requestAnimationFrame(tick);
    });
}

// The microphone for Ask Kita. listen() records one question and returns Whisper's words, or null with `error` set,
// so dictation and Talk With Kita share one path. cancel() drops a recording or transcription without an error. The recording goes to POST /transcriptions only and is kept nowhere.
export function useVoiceRecorder({
    maxSeconds,
    silenceSeconds,
    onLevel,
}: {
    maxSeconds: number;
    silenceSeconds: number;
    onLevel: (level: number) => void;
}) {
    const supported = useSyncExternalStore(never, voiceSupported, () => false);
    const [state, setState] = useState<RecorderState>('idle');
    const [error, setError] = useState<string | null>(null);
    const stopRecording = useRef<() => void>(() => {});
    const request = useRef<AbortController | null>(null);
    const cancelled = useRef(false);

    useEffect(
        () => () => {
            stopRecording.current();
            request.current?.abort();
        },
        [],
    );

    const listen = async (): Promise<string | null> => {
        setError(null);
        cancelled.current = false;
        let stream: MediaStream;

        try {
            stream = await navigator.mediaDevices.getUserMedia({
                audio: { echoCancellation: true, noiseSuppression: true },
            });
        } catch (failure) {
            setError(
                (failure as Error).name === 'NotAllowedError'
                    ? 'Allow the microphone to talk to Kita.'
                    : 'Kita could not open the microphone.',
            );

            return null;
        }

        setState('listening');
        const { audio, heard } = await record(
            stream,
            { maxSeconds, silenceSeconds },
            onLevel,
            (stop) => {
                stopRecording.current = stop;
            },
        );
        stream.getTracks().forEach((track) => track.stop());
        stopRecording.current = () => {};

        if (cancelled.current) {
            setState('idle');

            return null;
        }

        if (!heard) {
            setState('idle');
            setError('Kita did not hear anything. Try again.');

            return null;
        }

        setState('transcribing');
        const body = new FormData();
        body.append(
            'audio',
            audio,
            `question.${audio.type.includes('mp4') ? 'mp4' : 'webm'}`,
        );
        request.current = new AbortController();

        try {
            const response = await http.getClient().request({
                method: 'post',
                url: storeTranscription().url,
                data: body,
                headers: { Accept: 'application/json' },
                signal: request.current.signal,
            });
            const data = (
                JSON.parse(response.data) as {
                    data?: { status?: string; text?: string };
                }
            ).data;

            if (data?.status === 'busy') {
                setError(BUSY_TEXT);
            } else if (data?.status === 'off') {
                setError('Ask Kita is off right now. Try again later.');
            } else if (data?.text) {
                return data.text;
            } else {
                setError(
                    'Kita did not catch that. Try again or type your question.',
                );
            }
        } catch (failure) {
            if (cancelled.current) return null;

            const response = (
                failure as { response?: { status: number; data: string } }
            ).response;
            setError(
                response?.status === 429
                    ? BUSY_TEXT
                    : 'Kita could not hear that just now. Try again or type your question.',
            );
        } finally {
            setState('idle');
        }

        return null;
    };

    return {
        supported,
        state,
        error,
        listen,
        stop: () => stopRecording.current(),
        cancel: () => {
            cancelled.current = true;
            stopRecording.current();
            request.current?.abort();
        },
        clearError: () => setError(null),
    };
}
