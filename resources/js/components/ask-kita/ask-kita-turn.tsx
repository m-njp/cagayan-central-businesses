import { http } from '@inertiajs/react';
import type { PointerEvent, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Textarea } from '@/components/ui/textarea';
import { prefersReducedMotion, useSpring } from '@/hooks/use-spring';
import type { AskSource, AskTurn } from '@/lib/ask-kita';
import { REVEAL_STEP_MS, canRetry, sentences } from '@/lib/ask-kita';
import { icons } from '@/lib/icons';
import { cn } from '@/lib/utils';
import { store as storeFeedback } from '@/routes/public/answer-feedback';

// New messages rise into place; turns already in the thread when the dialog opened appear as they are.
export function Rise({
    animate,
    children,
}: {
    animate: boolean;
    children: ReactNode;
}) {
    const element = useRef<HTMLDivElement>(null);

    useSpring(
        1,
        (value) => {
            if (element.current) {
                element.current.style.opacity = String(
                    Math.min(Math.max(value, 0), 1),
                );
                element.current.style.transform = `translateY(${(1 - value) * 16}px)`;
            }
        },
        { from: animate ? 0 : 1 },
    );

    return <div ref={element}>{children}</div>;
}

export function Question({ text }: { text: string }) {
    return (
        <p className="ml-auto max-w-[85%] rounded-sm bg-muted px-3 py-2 type-body break-words whitespace-pre-line">
            {text}
        </p>
    );
}

// The small name line above each of Kita's replies.
export function KitaLabel() {
    return (
        <p className="flex items-center gap-2 type-label text-muted-foreground">
            <img
                src="/brand/kita-mark.svg"
                alt=""
                className="size-4 dark:hidden"
            />
            <img
                src="/brand/kita-mark-reverse.svg"
                alt=""
                className="hidden size-4 dark:block"
            />
            Kita
        </p>
    );
}

// How many sentences of a new answer are showing. The server checked the whole answer before it arrived; this only
// paces it, so a long answer does not land as one wall of text.
function useReveal(count: number, animate: boolean): number {
    const [shown, setShown] = useState(animate ? 0 : count);

    useEffect(() => {
        if (shown >= count) return;

        if (prefersReducedMotion()) {
            setShown(count);

            return;
        }

        const timer = window.setTimeout(
            () => setShown((current) => current + 1),
            shown === 0 ? 0 : REVEAL_STEP_MS,
        );

        return () => window.clearTimeout(timer);
    }, [shown, count]);

    return shown;
}

export function Turn({
    turn,
    fresh,
    noteMax,
    busy,
    onRetry,
}: {
    turn: AskTurn;
    fresh: boolean;
    noteMax: number;
    busy: boolean;
    onRetry: () => void;
}) {
    const { reply } = turn;
    const pieces = sentences(reply.text);
    const shown = useReveal(pieces.length, fresh);
    const revealed = shown >= pieces.length;
    const rateable =
        reply.status === 'answered' || reply.status === 'not_found';

    return (
        <div className="flex flex-col gap-3">
            <Question text={turn.question} />
            <KitaLabel />
            {/* Hidden sentences keep their space, so the thread does not jump while the answer appears. */}
            <p className="type-body break-words whitespace-pre-line">
                {pieces.map((piece, index) => (
                    <span
                        key={index}
                        className={cn(
                            'motion-safe:transition-opacity motion-safe:duration-(--duration-base) motion-safe:ease-out-soft',
                            index < shown ? 'opacity-100' : 'opacity-0',
                        )}
                    >
                        {piece}
                    </span>
                ))}
            </p>
            {revealed && (
                <>
                    {reply.sources.length > 0 && (
                        <SourcesChip sources={reply.sources} />
                    )}
                    {canRetry(reply) ? (
                        <Button
                            variant="outline"
                            size="sm"
                            className="self-start"
                            disabled={busy}
                            onClick={onRetry}
                        >
                            <icons.retry aria-hidden="true" />
                            Try Again
                        </Button>
                    ) : (
                        rateable && (
                            <div className="-ml-2 flex flex-wrap items-center gap-1">
                                <AnswerFeedback turn={turn} noteMax={noteMax} />
                            </div>
                        )
                    )}
                </>
            )}
        </div>
    );
}

function sourceLink(source: AskSource) {
    const external = /^https?:\/\//.test(source.url);

    return {
        href: source.url,
        target: external ? '_blank' : undefined,
        rel: external ? 'noreferrer' : undefined,
    };
}

const CHIP =
    'inline-flex h-control-compact max-w-full items-center gap-1.5 self-start rounded-sm border bg-card px-2 type-meta outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 motion-safe:transition-colors motion-safe:duration-(--duration-quick) [&_svg]:size-3.5 [&_svg]:shrink-0';

// One chip per answer: the first source and "+N". The full list opens on hover or focus with a mouse, and on a tap on
// touch screens, as a menu of links.
export function SourcesChip({
    sources,
    className,
}: {
    sources: AskSource[];
    className?: string;
}) {
    const [open, setOpen] = useState(false);
    const timer = useRef(0);
    const [first, ...rest] = sources;

    if (rest.length === 0) {
        return (
            <a {...sourceLink(first)} className={cn(CHIP, className)}>
                <icons.document aria-hidden="true" />
                <span className="truncate underline underline-offset-4">
                    {first.title}
                </span>
            </a>
        );
    }

    const hover = (next: boolean) => (event: PointerEvent) => {
        if (event.pointerType !== 'mouse') return;
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => setOpen(next), next ? 0 : 150);
    };

    return (
        <DropdownMenu open={open} onOpenChange={setOpen} modal={false}>
            <DropdownMenuTrigger
                className={cn(CHIP, className)}
                aria-label={`Sources: ${first.title} and ${rest.length} more`}
                onPointerEnter={hover(true)}
                onPointerLeave={hover(false)}
                onPointerDown={(event) => {
                    // A hover already opened it; a click should not close it again.
                    if (event.pointerType === 'mouse' && open)
                        event.preventDefault();
                }}
            >
                <icons.document aria-hidden="true" />
                <span className="truncate">{first.title}</span>
                <span className="font-mono text-muted-foreground tabular-nums">
                    +{rest.length}
                </span>
            </DropdownMenuTrigger>
            <DropdownMenuContent
                align="start"
                className="max-w-[min(24rem,calc(100vw-2rem))]"
                onPointerEnter={hover(true)}
                onPointerLeave={hover(false)}
            >
                {sources.map((source) => (
                    <DropdownMenuItem key={source.url} asChild>
                        <a {...sourceLink(source)} className="cursor-pointer">
                            {source.title}
                        </a>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

// Helpful or Not Helpful, with an optional short note after Not Helpful. Confirmed in place: the dialog stays open.
function AnswerFeedback({ turn, noteMax }: { turn: AskTurn; noteMax: number }) {
    const [state, setState] = useState<
        'idle' | 'note' | 'sending' | 'sent' | 'failed'
    >('idle');
    const [note, setNote] = useState('');

    const send = async (helpful: boolean) => {
        setState('sending');

        try {
            await http.getClient().request({
                method: 'post',
                url: storeFeedback().url,
                data: {
                    question: turn.question,
                    answer: turn.reply.text,
                    status: turn.reply.status,
                    helpful,
                    note: helpful || note.trim() === '' ? null : note.trim(),
                },
                headers: { Accept: 'application/json' },
            });
            setState('sent');
        } catch {
            setState('failed');
        }
    };

    if (state === 'sent') {
        return (
            <p className="px-2 type-meta text-muted-foreground">
                Thanks for the feedback.
            </p>
        );
    }

    if (state === 'note' || (state === 'sending' && note !== '')) {
        return (
            <form
                className="flex basis-full flex-col gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    void send(false);
                }}
            >
                <Textarea
                    rows={2}
                    value={note}
                    maxLength={noteMax}
                    aria-label="What Was Missing"
                    placeholder="What was missing?"
                    className="resize-none bg-card"
                    onChange={(event) => setNote(event.target.value)}
                />
                <Button
                    type="submit"
                    variant="outline"
                    size="sm"
                    className="self-start"
                    disabled={state === 'sending'}
                >
                    Send Feedback
                </Button>
            </form>
        );
    }

    return (
        <>
            <Button
                variant="ghost"
                size="icon"
                aria-label="Helpful"
                title="Helpful"
                disabled={state === 'sending'}
                onClick={() => void send(true)}
            >
                <icons.helpful aria-hidden="true" />
            </Button>
            <Button
                variant="ghost"
                size="icon"
                aria-label="Not Helpful"
                title="Not Helpful"
                disabled={state === 'sending'}
                onClick={() => setState('note')}
            >
                <icons.notHelpful aria-hidden="true" />
            </Button>
            {state === 'failed' && (
                <span role="alert" className="type-meta text-destructive">
                    Feedback could not be sent. Try again.
                </span>
            )}
        </>
    );
}
