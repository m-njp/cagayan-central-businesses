import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import {
    KitaLabel,
    Question,
    Rise,
    Turn,
} from '@/components/ask-kita/ask-kita-turn';
import { TalkWithKita } from '@/components/ask-kita/talk-with-kita';
import { Button } from '@/components/ui/button';
import { DialogTitle } from '@/components/ui/dialog';
import { FocusDialog } from '@/components/ui/focus-dialog';
import { Textarea } from '@/components/ui/textarea';
import { useAskKita } from '@/hooks/use-ask-kita';
import { prefersReducedMotion } from '@/hooks/use-spring';
import { useTalk } from '@/hooks/use-talk';
import { useVoiceRecorder } from '@/hooks/use-voice-recorder';
import type { AskKitaSettings } from '@/lib/ask-kita';
import { SUGGESTED_QUESTIONS, plainText, waitStep } from '@/lib/ask-kita';
import { icons } from '@/lib/icons';
import { cn } from '@/lib/utils';

const WIDE = '(min-width: 64rem)';

function useWide(): boolean {
    return useSyncExternalStore(
        (change) => {
            const query = window.matchMedia(WIDE);
            query.addEventListener('change', change);

            return () => query.removeEventListener('change', change);
        },
        () => window.matchMedia(WIDE).matches,
        () => true,
    );
}

// Three halftone dots that pulse in turn while Kita writes an answer.
function Thinking() {
    return (
        <span aria-hidden="true" className="inline-flex gap-1">
            {[0, 150, 300].map((delay) => (
                <span
                    key={delay}
                    className="size-1.5 rounded-full bg-primary motion-safe:animate-pulse"
                    style={{ animationDelay: `${delay}ms` }}
                />
            ))}
        </span>
    );
}

// Ask Kita in the full-page blur (design.md, "Ask Kita"): one centered reading column, questions typed or dictated in
// the composer, and Talk With Kita for a spoken conversation in the same thread.
export function AskKitaDialog({
    settings,
    onClosed,
}: {
    settings: AskKitaSettings;
    onClosed: () => void;
}) {
    const { turns, pending, error, ask, clear, clearError } = useAskKita();
    const talk = useTalk({ settings, ask });
    const meter = useRef<HTMLSpanElement>(null);
    const recorder = useVoiceRecorder({
        maxSeconds: settings.recordMaxSeconds,
        silenceSeconds: settings.silenceSeconds,
        onLevel: (level) => {
            if (meter.current)
                meter.current.style.transform = `scale(${1 + level * 0.6})`;
        },
    });
    const [open, setOpen] = useState(true);
    const [talking, setTalking] = useState(false);
    const [draft, setDraft] = useState('');
    const [elapsed, setElapsed] = useState(0);
    const thread = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLTextAreaElement>(null);
    const initialTurns = useRef(new Set(turns.map((turn) => turn.id)));
    const wide = useWide();
    const latest = turns.at(-1) ?? null;
    const wait = waitStep(elapsed);
    const listening = recorder.state === 'listening';
    const notice = error ?? recorder.error;

    useEffect(() => {
        if (pending === null) {
            setElapsed(0);

            return;
        }

        const started = Date.now();
        const timer = window.setInterval(
            () => setElapsed((Date.now() - started) / 1000),
            1000,
        );

        return () => window.clearInterval(timer);
    }, [pending]);

    useEffect(() => {
        thread.current?.scrollTo({
            top: thread.current.scrollHeight,
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
        });
    }, [turns.length, pending, talking]);

    // The server suggests follow-ups for each answer; the opening questions stand in before the first one, and for a
    // reply kept from before suggestions existed.
    const suggestions =
        pending !== null
            ? []
            : latest === null
              ? SUGGESTED_QUESTIONS
              : latest.reply.suggestions?.length
                ? latest.reply.suggestions
                : latest.reply.status === 'not_found' ||
                    latest.reply.status === 'refused'
                  ? SUGGESTED_QUESTIONS
                  : [];

    const send = (question: string) => {
        if (question.trim() === '' || pending !== null) return;

        setDraft('');
        void ask(question);
        input.current?.focus();
    };

    // Dictation: the words land in the box, so the visitor reads them before sending. A tap while listening stops early.
    const dictate = async () => {
        if (listening) return recorder.stop();

        clearError();
        const words = await recorder.listen();

        if (words !== null) {
            setDraft((current) => `${current.trim()} ${words}`.trim());
            input.current?.focus();
        }
    };

    // Runs from the tap, so the browser lets Kita's voice play without another tap.
    const startTalking = () => {
        recorder.cancel();
        clearError();
        setTalking(true);
        talk.start();
    };

    const endTalking = () => {
        talk.pause();
        setTalking(false);
    };

    return (
        <FocusDialog
            open={open}
            onOpenChange={(next) => {
                if (next) return;
                talk.pause();
                recorder.cancel();
                setOpen(false);
            }}
            onCloseAutoFocus={(event) => {
                event.preventDefault();
                onClosed();
            }}
            closeButton
            className="top-0 left-0 flex h-dvh w-full max-w-none translate-x-0 translate-y-0 sm:max-w-none"
        >
            {talking ? (
                <TalkWithKita talk={talk} wide={wide} onEnd={endTalking} />
            ) : (
                <div className="mx-auto grid h-full w-full max-w-3xl grid-rows-[auto_minmax(0,1fr)_auto] gap-4 px-gutter pt-[max(--spacing(4),env(safe-area-inset-top))] pb-[max(--spacing(4),env(safe-area-inset-bottom))]">
                    <header className="flex min-h-touch items-center gap-2 pr-12">
                        <DialogTitle className="type-heading">
                            Ask Kita
                        </DialogTitle>
                        {turns.length > 0 && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="ml-auto"
                                onClick={clear}
                            >
                                <icons.reset aria-hidden="true" />
                                New Chat
                            </Button>
                        )}
                    </header>
                    <div
                        ref={thread}
                        className="flex min-h-0 scrollbar-quiet flex-col gap-8 overflow-y-auto pr-1"
                    >
                        {turns.map((turn) => {
                            const fresh = !initialTurns.current.has(turn.id);

                            return (
                                <Rise key={turn.id} animate={fresh}>
                                    <Turn
                                        turn={turn}
                                        fresh={fresh}
                                        noteMax={settings.noteMax}
                                        busy={pending !== null}
                                        onRetry={() =>
                                            void ask(turn.question, {
                                                replaceId: turn.id,
                                            })
                                        }
                                    />
                                </Rise>
                            );
                        })}
                        {pending !== null && (
                            <Rise animate>
                                <div className="flex flex-col gap-3">
                                    <Question text={pending} />
                                    <KitaLabel />
                                    <p
                                        aria-hidden="true"
                                        className="flex items-center gap-3 type-body text-muted-foreground"
                                    >
                                        <Thinking />
                                        {wait.line}
                                    </p>
                                </div>
                            </Rise>
                        )}
                        {suggestions.length > 0 && (
                            <div
                                className={cn(
                                    'flex flex-wrap gap-2',
                                    latest === null && 'mt-auto justify-center',
                                )}
                            >
                                {suggestions.map((question) => (
                                    <Button
                                        key={question}
                                        variant="outline"
                                        size="sm"
                                        onClick={() => send(question)}
                                    >
                                        {question}
                                    </Button>
                                ))}
                            </div>
                        )}
                    </div>
                    <div role="status" className="sr-only">
                        {listening
                            ? 'Listening'
                            : recorder.state === 'transcribing'
                              ? 'Writing down your question'
                              : pending !== null
                                ? wait.line
                                : plainText(latest?.reply.text ?? '')}
                    </div>
                    <form
                        className="flex flex-col gap-2"
                        onSubmit={(event) => {
                            event.preventDefault();
                            send(draft);
                        }}
                    >
                        <div className="flex items-end gap-2">
                            <div className="flex min-w-0 flex-1 items-end gap-1 rounded-sm border field-surface p-1 focus-within:ring-[3px] focus-within:ring-ring/50">
                                <Textarea
                                    ref={input}
                                    autoFocus
                                    rows={1}
                                    value={draft}
                                    maxLength={settings.questionMax}
                                    readOnly={recorder.state !== 'idle'}
                                    aria-label="Question"
                                    aria-invalid={error !== null}
                                    aria-describedby="ask-kita-note"
                                    placeholder={
                                        listening
                                            ? 'Listening'
                                            : recorder.state === 'transcribing'
                                              ? 'Writing down your question'
                                              : 'Ask about town finances or this site'
                                    }
                                    className="max-h-40 min-h-control resize-none border-0 bg-transparent shadow-none focus-visible:ring-0 dark:bg-transparent"
                                    onChange={(event) => {
                                        setDraft(event.target.value);
                                        clearError();
                                        recorder.clearError();
                                    }}
                                    onKeyDown={(event) => {
                                        if (
                                            event.key === 'Enter' &&
                                            !event.shiftKey &&
                                            !event.nativeEvent.isComposing
                                        ) {
                                            event.preventDefault();
                                            send(draft);
                                        }
                                    }}
                                />
                                {recorder.supported && (
                                    <span className="relative grid shrink-0 place-items-center">
                                        <span
                                            ref={meter}
                                            aria-hidden="true"
                                            className={cn(
                                                'absolute inset-0 rounded-full bg-primary/20',
                                                !listening && 'hidden',
                                            )}
                                        />
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant={
                                                listening ? 'default' : 'ghost'
                                            }
                                            aria-label={
                                                listening
                                                    ? 'Stop Listening'
                                                    : 'Speak a Question'
                                            }
                                            title={
                                                listening
                                                    ? 'Stop Listening'
                                                    : 'Speak a Question'
                                            }
                                            aria-pressed={listening}
                                            disabled={
                                                pending !== null ||
                                                recorder.state ===
                                                    'transcribing'
                                            }
                                            className="relative rounded-full"
                                            onClick={() => void dictate()}
                                        >
                                            {listening ? (
                                                <icons.stop aria-hidden="true" />
                                            ) : (
                                                <icons.mic aria-hidden="true" />
                                            )}
                                        </Button>
                                    </span>
                                )}
                                <Button
                                    type="submit"
                                    size="icon"
                                    aria-label="Send"
                                    title="Send"
                                    disabled={
                                        pending !== null ||
                                        recorder.state !== 'idle' ||
                                        draft.trim() === ''
                                    }
                                    className="shrink-0"
                                >
                                    <icons.send aria-hidden="true" />
                                </Button>
                            </div>
                            {talk.supported && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    aria-label="Talk With Kita"
                                    className="h-[calc(var(--spacing-control)+--spacing(2)+2px)] shrink-0"
                                    disabled={pending !== null}
                                    onClick={startTalking}
                                >
                                    <icons.voiceMode aria-hidden="true" />
                                    <span className="max-sm:hidden">
                                        Talk With Kita
                                    </span>
                                </Button>
                            )}
                        </div>
                        {notice !== null && (
                            <p
                                role="alert"
                                className="type-meta text-destructive"
                            >
                                {notice}
                            </p>
                        )}
                        <p
                            id="ask-kita-note"
                            className="type-meta text-muted-foreground"
                        >
                            Do not share personal details.
                        </p>
                    </form>
                </div>
            )}
        </FocusDialog>
    );
}
