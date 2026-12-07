import { http } from '@inertiajs/react';
import type { PointerEvent, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { ExactAmount } from '@/components/charts/exact-amount';
import { TrendMark } from '@/components/charts/trend-mark';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Surface } from '@/components/ui/surface';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { prefersReducedMotion, useSpring } from '@/hooks/use-spring';
import type {
    AskBlock,
    AskFeedbackVote,
    AskSource,
    AskSpan,
    AskTable,
    AskTableCell,
    AskTurn,
} from '@/lib/ask-kita';
import {
    REVEAL_STEP_MS,
    blocks,
    canRetry,
    plainText,
    tableToTsv,
} from '@/lib/ask-kita';
import { NOT_AVAILABLE, formatCount } from '@/lib/format';
import { icons } from '@/lib/icons';
import { formatExactPesos, formatShortPesos } from '@/lib/performance-format';
import { trendOf } from '@/lib/trend';
import { cn } from '@/lib/utils';
import { store as storeFeedback } from '@/routes/public/answer-feedback';

const COLLAPSE_ROWS_AFTER = 10;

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

    return (
        <div ref={element} className="min-w-0">
            {children}
        </div>
    );
}

export function Question({ text }: { text: string }) {
    return (
        <p className="ml-auto max-w-[85%] rounded-sm border bg-card px-3.5 py-2.5 type-body break-words whitespace-pre-line">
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

// How many blocks of a new answer are showing. The server checked the whole answer before it arrived; this only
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
    first,
    noteMax,
    busy,
    latest,
    onAsk,
    onRetry,
    onReveal,
    onFeedback,
    onNavigate,
}: {
    turn: AskTurn;
    fresh: boolean;
    first: boolean;
    noteMax: number;
    busy: boolean;
    latest: boolean;
    onAsk: (question: string) => void;
    onRetry: () => void;
    onReveal?: () => void;
    onFeedback: (vote: AskFeedbackVote) => void;
    onNavigate?: (url: string) => void;
}) {
    const { reply } = turn;
    const pieces = blocks(reply.text);
    const shown = useReveal(pieces.length, fresh);
    const revealed = shown >= pieces.length;
    const rateable =
        reply.status === 'answered' || reply.status === 'not_found';
    const tables = reply.tables ?? [];
    const links = reply.links ?? [];
    // Kita's next steps answer the question its latest reply ends with; older turns drop theirs.
    const offers = latest && !busy ? (reply.offers ?? []) : [];
    const noticeTone =
        reply.status === 'failed' || reply.status === 'busy'
            ? 'border-l-2 border-destructive/50 pl-3'
            : reply.status === 'clarify'
              ? 'border-l-2 border-primary/50 pl-3'
              : '';

    useEffect(() => {
        if (fresh && revealed) onReveal?.();
    }, [fresh, revealed, onReveal]);

    return (
        <div
            className={cn(
                'flex min-w-0 flex-col gap-3',
                !first && 'border-t border-border/60 pt-6',
            )}
        >
            <Question text={turn.question} />
            <KitaLabel />
            {/* Hidden blocks keep their space, so the thread does not jump while the answer appears. */}
            <div
                className={cn(
                    'flex flex-col gap-2 type-body break-words',
                    noticeTone,
                )}
            >
                {pieces.map((block, index) => (
                    <AnswerBlock
                        key={index}
                        block={block}
                        className={cn(
                            'motion-safe:transition-opacity motion-safe:duration-(--duration-base) motion-safe:ease-out-soft',
                            index < shown ? 'opacity-100' : 'opacity-0',
                        )}
                    />
                ))}
            </div>
            {revealed && (
                <>
                    {tables.map((table, index) => (
                        <AnswerTable key={index} table={table} />
                    ))}
                    {offers.length > 0 && (
                        <div className="flex flex-wrap gap-x-5 gap-y-1">
                            {offers.map((offer) => (
                                <button
                                    key={offer.question}
                                    type="button"
                                    title={offer.question}
                                    onClick={() => onAsk(offer.question)}
                                    className="cursor-pointer rounded-sm text-left type-body text-primary underline underline-offset-4 outline-none hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    {offer.label}
                                </button>
                            ))}
                        </div>
                    )}
                    {(reply.sources.length > 0 || links.length > 0) && (
                        <div className="flex flex-wrap items-center gap-2">
                            {reply.sources.length > 0 && (
                                <SourcesChip sources={reply.sources} />
                            )}
                            {links.map((link) => (
                                <a
                                    key={link.url}
                                    {...sourceLink(link)}
                                    onClick={() => onNavigate?.(link.url)}
                                    className={CHIP}
                                >
                                    <span className="truncate underline underline-offset-4">
                                        {link.title}
                                    </span>
                                    <icons.breadcrumb aria-hidden="true" />
                                </a>
                            ))}
                        </div>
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
                        <div className="-ml-2 flex flex-wrap items-center gap-1">
                            <CopyButton
                                label="Copy Answer"
                                text={plainText(reply.text)}
                            />
                            {rateable && (
                                <AnswerFeedback
                                    turn={turn}
                                    noteMax={noteMax}
                                    onFeedback={onFeedback}
                                />
                            )}
                        </div>
                    )}
                </>
            )}
        </div>
    );
}

function CopyButton({ label, text }: { label: string; text: string }) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(text);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            /* Clipboard may be unavailable in insecure contexts. */
        }
    };

    return (
        <Button
            type="button"
            variant="ghost"
            size="icon"
            aria-label={copied ? 'Copied' : label}
            title={copied ? 'Copied' : label}
            onClick={() => void copy()}
        >
            {copied ? (
                <icons.parsed aria-hidden="true" />
            ) : (
                <icons.copy aria-hidden="true" />
            )}
        </Button>
    );
}

function Spans({ spans }: { spans: AskSpan[] }) {
    return spans.map((span, index) =>
        span.bold ? (
            <strong key={index} className="font-semibold">
                {span.text}
            </strong>
        ) : (
            <span key={index}>{span.text}</span>
        ),
    );
}

function AnswerBlock({
    block,
    className,
}: {
    block: AskBlock;
    className: string;
}) {
    if (block.kind === 'paragraph') {
        return (
            <p className={className}>
                <Spans spans={block.spans} />
            </p>
        );
    }

    const List = block.kind === 'steps' ? 'ol' : 'ul';

    return (
        <List
            className={cn(
                'flex flex-col gap-1 pl-5',
                block.kind === 'steps' ? 'list-decimal' : 'list-disc',
                className,
            )}
        >
            {block.items.map((item, index) => (
                <li key={index}>
                    <Spans spans={item} />
                </li>
            ))}
        </List>
    );
}

// A figure as the Economy table shows it: shortened pesos with exact amount and change on hover, exact when toggled,
// or integer counts with YoY TrendMark arrows on multi-year business trends. Missing years always read N/A.
function TableFigure({
    cell,
    unit,
    exact,
}: {
    cell: AskTableCell | null;
    unit: 'peso' | 'count';
    exact: boolean;
}) {
    if (cell === null) {
        return (
            <span className="text-muted-foreground" title={NOT_AVAILABLE}>
                N/A
            </span>
        );
    }

    const trend = trendOf(cell.change);

    if (unit === 'count') {
        const countText = formatCount(Number(cell.value));

        if (cell.change === null) {
            return <>{countText}</>;
        }

        const delta = Number(cell.change);
        const detail = `${delta > 0 ? '+' : ''}${formatCount(delta)}${cell.percentChange === null ? '' : ` (${Number(cell.percentChange) > 0 ? '+' : ''}${Number(cell.percentChange).toFixed(1)}%)`} from the year before`;

        return (
            <span className="inline-flex items-center gap-1">
                <ExactAmount exact={countText} detail={detail}>
                    {countText}
                </ExactAmount>
                {trend && (
                    <span className={trend.tone}>
                        <TrendMark trend={trend} />
                    </span>
                )}
            </span>
        );
    }

    const change =
        cell.change === null
            ? null
            : `${formatExactPesos(cell.change)}${cell.percentChange === null ? '' : ` (${Number(cell.percentChange) > 0 ? '+' : ''}${Number(cell.percentChange).toFixed(1)}%)`} from the year before`;

    return (
        <span className="inline-flex items-center gap-1">
            {exact ? (
                formatExactPesos(cell.value)
            ) : (
                <ExactAmount
                    exact={formatExactPesos(cell.value)}
                    detail={change}
                >
                    {formatShortPesos(cell.value)}
                </ExactAmount>
            )}
            {trend && (
                <span className={trend.tone}>
                    <TrendMark trend={trend} />
                </span>
            )}
        </span>
    );
}

// Answer tables sit inside Surface (design.md, "Surfaces and Page Headers") so solid bg-card prevents backdrop bleed,
// and expose zero-request client-side Short/Exact toggling, TSV copy, Rank numbers, and Top-10 collapse on long lists.
function AnswerTable({ table }: { table: AskTable }) {
    const [exact, setExact] = useState(table.exact);
    const [expanded, setExpanded] = useState(false);
    const hasPesos = table.columns.some((column) => column.unit === 'peso');
    const summaryRows = table.rows.filter(
        (row) => row.label === 'Sum of Reporting Towns',
    );
    const itemRows = table.rows.filter(
        (row) => row.label !== 'Sum of Reporting Towns',
    );
    const collapsible = itemRows.length > COLLAPSE_ROWS_AFTER;
    const visibleItems =
        collapsible && !expanded
            ? itemRows.slice(0, COLLAPSE_ROWS_AFTER)
            : itemRows;
    const displayedRows = [...visibleItems, ...summaryRows];

    const wideTable = table.columns.length >= 4;

    return (
        <Surface
            title={table.title}
            className="max-w-full [&_[data-slot=table-container]]:scrollbar-quiet"
            toolbar={
                <>
                    {hasPesos && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            aria-pressed={exact}
                            onClick={() => setExact((current) => !current)}
                        >
                            {exact ? 'Short Amounts' : 'Exact Amounts'}
                        </Button>
                    )}
                    <CopyButton label="Copy Table" text={tableToTsv(table)} />
                </>
            }
            footer={
                collapsible || table.note ? (
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        {table.note ? (
                            <p className="type-meta text-muted-foreground">
                                {table.note}
                            </p>
                        ) : (
                            <span />
                        )}
                        {collapsible && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                onClick={() =>
                                    setExpanded((current) => !current)
                                }
                            >
                                {expanded
                                    ? `Show Top ${COLLAPSE_ROWS_AFTER}`
                                    : `Show All ${itemRows.length} Rows`}
                            </Button>
                        )}
                    </div>
                ) : undefined
            }
        >
            <Table data-striped className={cn(wideTable && 'type-data')}>
                <TableHeader>
                    <TableRow>
                        {table.ranked && (
                            <TableHead className="w-10 text-right">#</TableHead>
                        )}
                        <TableHead
                            className={cn(
                                wideTable &&
                                    !table.ranked &&
                                    'sticky left-0 z-10 bg-card shadow-[1px_0_0_var(--border)]',
                            )}
                        />
                        {table.columns.map((column) => (
                            <TableHead
                                key={column.label}
                                className="text-right"
                            >
                                {column.label}
                            </TableHead>
                        ))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {displayedRows.map((row, rowIndex) => {
                        const isSummary =
                            row.label === 'Sum of Reporting Towns';
                        const stickyCellBg = isSummary
                            ? 'bg-muted'
                            : rowIndex % 2 === 1
                              ? 'bg-muted'
                              : 'bg-card';

                        return (
                            <TableRow
                                key={row.label}
                                data-plain={isSummary ? '' : undefined}
                                className={cn(
                                    isSummary &&
                                        'border-t-2 bg-muted/60 font-medium',
                                )}
                            >
                                {table.ranked && (
                                    <TableCell className="text-right font-mono text-muted-foreground tabular-nums">
                                        {isSummary ? '' : rowIndex + 1}
                                    </TableCell>
                                )}
                                <TableHead
                                    scope="row"
                                    className={cn(
                                        isSummary
                                            ? 'font-medium'
                                            : 'font-normal',
                                        wideTable &&
                                            !table.ranked &&
                                            `sticky left-0 z-10 ${stickyCellBg} shadow-[1px_0_0_var(--border)]`,
                                    )}
                                >
                                    {row.label}
                                </TableHead>
                                {row.cells.map((cell, index) => (
                                    <TableCell
                                        key={index}
                                        className="text-right font-mono tabular-nums"
                                    >
                                        <TableFigure
                                            cell={cell}
                                            unit={
                                                table.columns[index]?.unit ??
                                                'peso'
                                            }
                                            exact={exact}
                                        />
                                    </TableCell>
                                ))}
                            </TableRow>
                        );
                    })}
                </TableBody>
            </Table>
        </Surface>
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

// One chip per answer: only real data-backed sources (COA reports, system datasets, verified official URLs).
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

// Helpful or Not Helpful, with an optional note and Cancel option, persisted on the turn across dialog reopens.
function AnswerFeedback({
    turn,
    noteMax,
    onFeedback,
}: {
    turn: AskTurn;
    noteMax: number;
    onFeedback: (vote: AskFeedbackVote) => void;
}) {
    const [state, setState] = useState<
        'idle' | 'note' | 'sending' | 'sent' | 'failed'
    >(turn.feedback ? 'sent' : 'idle');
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
            onFeedback(helpful ? 'helpful' : 'not_helpful');
        } catch {
            setState('failed');
        }
    };

    if (state === 'sent' || turn.feedback) {
        return (
            <p className="px-2 type-meta text-muted-foreground">
                Thanks for the feedback.
            </p>
        );
    }

    if (state === 'note' || (state === 'sending' && note !== '')) {
        return (
            <form
                className="mt-1 flex basis-full flex-col gap-2 pl-2"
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
                <div className="flex items-center gap-2">
                    <Button
                        type="submit"
                        variant="outline"
                        size="sm"
                        disabled={state === 'sending'}
                    >
                        Send Feedback
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={state === 'sending'}
                        onClick={() => {
                            setNote('');
                            setState('idle');
                        }}
                    >
                        Cancel
                    </Button>
                </div>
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
