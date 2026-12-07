import {
    useCallback,
    useEffect,
    useRef,
    useState,
    useSyncExternalStore,
} from 'react';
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
import type { AskKitaSettings, AskTurn } from '@/lib/ask-kita';
import { STARTER_CARDS, plainText, waitStep } from '@/lib/ask-kita';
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

// Three halftone dots that pulse in turn while Kita prepares an answer.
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

// Ask Kita in the full-page blur: centered empty state with starter cards, Surface tables, offers under the latest
// answer, smart auto-scroll with Jump to Latest, Stop/Cancel support, and Talk With Kita in the same thread.
export function AskKitaDialog({
    settings,
    onClosed,
}: {
    settings: AskKitaSettings;
    onClosed: () => void;
}) {
    const {
        turns,
        pending,
        error,
        ask,
        cancel,
        clear,
        restore,
        setFeedback,
        clearError,
    } = useAskKita();
    const talk = useTalk({ settings, ask, apiError: error });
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
    const [nearBottom, setNearBottom] = useState(true);
    const [clearedTurns, setClearedTurns] = useState<AskTurn[] | null>(null);
    const thread = useRef<HTMLDivElement>(null);
    const input = useRef<HTMLTextAreaElement>(null);
    const initialTurns = useRef(new Set(turns.map((turn) => turn.id)));
    const wide = useWide();
    const latest = turns.at(-1) ?? null;
    const wait = waitStep(elapsed);
    const listening = recorder.state === 'listening';
    const notice = error ?? recorder.error;
    const showCharCount =
        draft.length >= Math.floor(settings.questionMax * 0.75);

    const scrollToBottom = useCallback((smooth = true) => {
        const node = thread.current;
        if (!node) return;
        node.scrollTo({
            top: node.scrollHeight,
            behavior: smooth && !prefersReducedMotion() ? 'smooth' : 'auto',
        });
    }, []);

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
        scrollToBottom(true);
    }, [turns.length, pending, talking, scrollToBottom]);

    const handleReveal = useCallback(() => {
        if (nearBottom) scrollToBottom(true);
    }, [nearBottom, scrollToBottom]);

    const handleThreadScroll = () => {
        const node = thread.current;
        if (!node) return;
        const distance = node.scrollHeight - node.scrollTop - node.clientHeight;
        setNearBottom(distance < 80);
    };

    const send = (question: string) => {
        if (question.trim() === '' || pending !== null) return;

        setClearedTurns(null);
        setDraft('');
        setNearBottom(true);
        void ask(question);
        input.current?.focus();
    };

    const stopRequest = () => {
        const cancelled = cancel();
        if (cancelled) setDraft(cancelled);
        input.current?.focus();
    };

    const handleNewChat = () => {
        if (turns.length >= 2) {
            setClearedTurns(turns);
        }
        clear();
        input.current?.focus();
    };

    const handleUndoClear = () => {
        if (clearedTurns) {
            restore(clearedTurns);
            setClearedTurns(null);
        }
    };

    // Close the overlay when navigating to an in-page anchor (such as /#wish-cloud on Home).
    const handleNavigate = (url: string) => {
        if (url.startsWith('/') && url.includes('#')) {
            setOpen(false);
        }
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
            initialFocusRef={input}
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
                <div className="mx-auto grid h-full w-full max-w-3xl grid-cols-[minmax(0,1fr)] grid-rows-[auto_minmax(0,1fr)_auto] gap-3 px-gutter pt-[max(--spacing(4),env(safe-area-inset-top))] pb-[max(--spacing(4),env(safe-area-inset-bottom))]">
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
                                onClick={handleNewChat}
                            >
                                <icons.reset aria-hidden="true" />
                                New Chat
                            </Button>
                        )}
                    </header>

                    <div className="relative flex min-h-0 min-w-0 flex-col">
                        <div
                            ref={thread}
                            onScroll={handleThreadScroll}
                            className="flex min-h-0 min-w-0 flex-1 scrollbar-quiet flex-col gap-6 overflow-y-auto pr-1 pb-2"
                        >
                            {turns.length === 0 && pending === null ? (
                                <div className="my-auto flex flex-col items-center gap-6 py-4">
                                    <div className="flex flex-col items-center gap-2 text-center">
                                        <img
                                            src="/brand/kita-mark.svg"
                                            alt=""
                                            className="size-9 dark:hidden"
                                        />
                                        <img
                                            src="/brand/kita-mark-reverse.svg"
                                            alt=""
                                            className="hidden size-9 dark:block"
                                        />
                                        <p className="max-w-md type-body text-muted-foreground">
                                            Ask about Cagayan's COA government
                                            finances, town rankings, business
                                            industry trends, or resident wishes.
                                        </p>
                                    </div>
                                    <div className="grid w-full gap-2 sm:grid-cols-2">
                                        {STARTER_CARDS.map((card) => {
                                            const Icon = icons[card.icon];

                                            return (
                                                <button
                                                    key={card.question}
                                                    type="button"
                                                    onClick={() =>
                                                        send(card.question)
                                                    }
                                                    className="flex cursor-pointer items-center gap-2.5 rounded-sm border bg-card px-3.5 py-3 text-left outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 motion-safe:transition-colors motion-safe:duration-(--duration-quick)"
                                                >
                                                    <Icon
                                                        aria-hidden="true"
                                                        className="size-4 shrink-0 text-muted-foreground"
                                                    />
                                                    <span className="type-body text-foreground">
                                                        {card.question}
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                    {clearedTurns && (
                                        <div className="flex items-center gap-3 rounded-sm border bg-card px-3 py-1.5 type-meta">
                                            <span className="text-muted-foreground">
                                                Chat cleared.
                                            </span>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={handleUndoClear}
                                            >
                                                Undo
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <>
                                    {turns.map((turn, index) => {
                                        const fresh = !initialTurns.current.has(
                                            turn.id,
                                        );

                                        return (
                                            <Rise key={turn.id} animate={fresh}>
                                                <Turn
                                                    turn={turn}
                                                    fresh={fresh}
                                                    first={index === 0}
                                                    noteMax={settings.noteMax}
                                                    busy={pending !== null}
                                                    latest={
                                                        index ===
                                                        turns.length - 1
                                                    }
                                                    onAsk={send}
                                                    onReveal={handleReveal}
                                                    onNavigate={handleNavigate}
                                                    onFeedback={(vote) =>
                                                        setFeedback(
                                                            turn.id,
                                                            vote,
                                                        )
                                                    }
                                                    onRetry={() =>
                                                        void ask(
                                                            turn.question,
                                                            {
                                                                replaceId:
                                                                    turn.id,
                                                            },
                                                        )
                                                    }
                                                />
                                            </Rise>
                                        );
                                    })}
                                    {pending !== null && (
                                        <Rise animate>
                                            <div
                                                className={cn(
                                                    'flex flex-col gap-3',
                                                    turns.length > 0 &&
                                                        'border-t border-border/60 pt-6',
                                                )}
                                            >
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
                                </>
                            )}
                        </div>

                        {!nearBottom && turns.length > 0 && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    setNearBottom(true);
                                    scrollToBottom(true);
                                }}
                                className="absolute right-2 bottom-2 z-10 bg-card shadow-xs"
                            >
                                <icons.expand aria-hidden="true" />
                                Jump to Latest
                            </Button>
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
                                              : 'Ask about town finances, business trends, or wishes'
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
                                {pending !== null ? (
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="outline"
                                        aria-label="Stop"
                                        title="Stop"
                                        className="shrink-0"
                                        onClick={stopRequest}
                                    >
                                        <icons.stop aria-hidden="true" />
                                    </Button>
                                ) : (
                                    <Button
                                        type="submit"
                                        size="icon"
                                        aria-label="Send"
                                        title="Send"
                                        disabled={
                                            recorder.state !== 'idle' ||
                                            draft.trim() === ''
                                        }
                                        className="shrink-0"
                                    >
                                        <icons.send aria-hidden="true" />
                                    </Button>
                                )}
                            </div>
                            {talk.supported && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    aria-label="Talk With Kita"
                                    className="h-[calc(var(--spacing-control)+--spacing(2)+2px)] shrink-0 bg-card"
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
                        <div className="flex items-center justify-between gap-2">
                            <p
                                id="ask-kita-note"
                                className="type-meta text-muted-foreground"
                            >
                                Do not share personal details.
                            </p>
                            {showCharCount && (
                                <span className="font-mono type-meta text-muted-foreground tabular-nums">
                                    {draft.length} / {settings.questionMax}
                                </span>
                            )}
                        </div>
                    </form>
                </div>
            )}
        </FocusDialog>
    );
}
