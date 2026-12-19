import { Fragment, useRef, useState } from 'react';
import { FinanceCropDialog } from '@/components/capitol/finance-crop-dialog';
import { FinanceReviewDialog } from '@/components/capitol/finance-review-dialog';
import { SourceCheckFlag } from '@/components/capitol/source-checks';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Surface } from '@/components/ui/surface';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    formatExactPesos,
    formatFinanceSource,
} from '@/lib/performance-format';
import { icons } from '@/lib/icons';
import { FIGURE_STATUS } from '@/lib/registry';
import type {
    FinanceFigureRow,
    FinanceIssue,
    FinanceReport,
} from '@/types/finance';

/** Published on the automatic checks alone: it waits for a person as a Pending figure does (D55). */
function checkedAutomatically(figure: FinanceFigureRow) {
    return figure.status === 'verified' && figure.verification === 'automatic';
}

export function FinanceFiguresTable({
    report,
    fiscalYear,
    checks,
}: {
    report: FinanceReport;
    fiscalYear: number;
    checks: FinanceIssue[];
}) {
    const [reviewing, setReviewing] = useState(false);
    const [selected, setSelected] = useState<string[]>([]);
    const [decision, setDecision] = useState<'verified' | 'rejected' | null>(
        null,
    );
    const reviewTrigger = useRef<HTMLButtonElement>(null);
    const [cropped, setCropped] = useState<FinanceFigureRow | null>(null);
    const cropTrigger = useRef<HTMLButtonElement | null>(null);
    const figures = report.figures.filter(
        (figure) => figure.fiscalYear === fiscalYear,
    );
    const groups = [...new Set(figures.map((figure) => figure.group))];
    const reviewable = figures.filter(
        (figure) =>
            (figure.status === 'pending' || checkedAutomatically(figure)) &&
            !figure.enteredByYou,
    );
    const toggle = (id: string, checked: boolean) =>
        setSelected((ids) =>
            checked ? [...ids, id] : ids.filter((value) => value !== id),
        );
    const openReview = (
        value: 'verified' | 'rejected',
        trigger: HTMLButtonElement,
    ) => {
        reviewTrigger.current = trigger;
        setDecision(value);
    };
    if (!figures.length)
        return (
            <Surface padded>
                <p className="type-body text-muted-foreground">
                    No figures for this fiscal year.
                </p>
            </Surface>
        );
    return (
        <div className="flex min-w-0 flex-col gap-2">
            {report.canReview && reviewable.length > 0 && (
                <div className="flex flex-wrap items-center justify-end gap-2">
                    {selected.length > 0 && (
                        <>
                            <span className="type-meta">
                                <span className="font-mono tabular-nums">
                                    {selected.length}
                                </span>{' '}
                                selected
                            </span>
                            <Button
                                size="sm"
                                onClick={(event) =>
                                    openReview('verified', event.currentTarget)
                                }
                            >
                                Verify
                            </Button>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={(event) =>
                                    openReview('rejected', event.currentTarget)
                                }
                            >
                                Return
                            </Button>
                        </>
                    )}
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => {
                            setReviewing(!reviewing);
                            setSelected([]);
                        }}
                    >
                        {reviewing ? 'Cancel Review' : 'Review Figures'}
                    </Button>
                </div>
            )}
            <Surface>
                <Table className="w-full min-w-[40rem] table-fixed">
                    <colgroup>
                        {reviewing && <col className="w-10" />}
                        <col />
                        <col className="w-1/4" />
                        <col className="w-[30%]" />
                        <col className="w-32" />
                    </colgroup>
                    <TableHeader>
                        <TableRow>
                            {reviewing && (
                                <TableHead>
                                    <input
                                        type="checkbox"
                                        className="size-4 accent-primary"
                                        aria-label="Select all pending figures"
                                        checked={
                                            selected.length ===
                                                reviewable.length &&
                                            selected.length > 0
                                        }
                                        disabled={
                                            reviewable.length >
                                            report.limits.reviewBatchMax
                                        }
                                        onChange={(event) =>
                                            setSelected(
                                                event.target.checked
                                                    ? reviewable.map(
                                                          (figure) => figure.id,
                                                      )
                                                    : [],
                                            )
                                        }
                                    />
                                </TableHead>
                            )}
                            <TableHead>Item</TableHead>
                            <TableHead className="text-right">
                                Amount in PHP (₱)
                            </TableHead>
                            <TableHead>Source</TableHead>
                            <TableHead>Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {groups.map((group) => {
                            const rows = figures.filter(
                                (figure) => figure.group === group,
                            );
                            return (
                                <Fragment key={group}>
                                    <TableRow className="bg-muted/40 hover:bg-muted/40">
                                        <TableCell
                                            colSpan={reviewing ? 5 : 4}
                                            className="py-2 type-body font-medium"
                                        >
                                            {rows[0].groupLabel}
                                        </TableCell>
                                    </TableRow>
                                    {rows.map((figure) => (
                                        <TableRow key={figure.id}>
                                            {reviewing && (
                                                <TableCell>
                                                    {reviewable.includes(
                                                        figure,
                                                    ) && (
                                                        <input
                                                            type="checkbox"
                                                            className="size-4 accent-primary"
                                                            aria-label={`Select ${figure.label} ${figure.fiscalYear} ${figure.basis === 'budget_final' ? 'Final Budget' : 'Actual'}`}
                                                            checked={selected.includes(
                                                                figure.id,
                                                            )}
                                                            disabled={
                                                                !selected.includes(
                                                                    figure.id,
                                                                ) &&
                                                                selected.length >=
                                                                    report
                                                                        .limits
                                                                        .reviewBatchMax
                                                            }
                                                            onChange={(event) =>
                                                                toggle(
                                                                    figure.id,
                                                                    event.target
                                                                        .checked,
                                                                )
                                                            }
                                                        />
                                                    )}
                                                </TableCell>
                                            )}
                                            <TableCell className="whitespace-normal">
                                                <span className="flex items-start justify-between gap-1">
                                                    <span className="type-body">
                                                        {figure.label}
                                                    </span>
                                                    <SourceCheckFlag
                                                        subject={figure.label}
                                                        issues={checks.filter(
                                                            (issue) =>
                                                                issue.line ===
                                                                figure.line,
                                                        )}
                                                    />
                                                </span>
                                                {figure.basis ===
                                                    'budget_final' && (
                                                    <span className="block type-meta">
                                                        Final Budget
                                                    </span>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right font-mono tabular-nums">
                                                {formatExactPesos(figure.value)}
                                            </TableCell>
                                            <TableCell className="type-meta whitespace-nowrap">
                                                <span className="flex items-center justify-between gap-1">
                                                    <span>
                                                        {figure.sourceUrl ? (
                                                            <a
                                                                href={
                                                                    figure.sourceUrl
                                                                }
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="underline underline-offset-4"
                                                                title={[
                                                                    figure.source,
                                                                    figure.location,
                                                                ]
                                                                    .filter(
                                                                        Boolean,
                                                                    )
                                                                    .join(' ')}
                                                                aria-label={`${formatFinanceSource(figure.source, figure.location)} (opens in a new tab)`}
                                                            >
                                                                {formatFinanceSource(
                                                                    figure.source,
                                                                    figure.location,
                                                                )}
                                                            </a>
                                                        ) : (
                                                            formatFinanceSource(
                                                                figure.source,
                                                                figure.location,
                                                            )
                                                        )}
                                                    </span>
                                                    {figure.croppable && (
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="-my-1 size-6! shrink-0"
                                                            aria-label={`Printed Row for ${figure.label}`}
                                                            onClick={(
                                                                event,
                                                            ) => {
                                                                cropTrigger.current =
                                                                    event.currentTarget;
                                                                setCropped(
                                                                    figure,
                                                                );
                                                            }}
                                                        >
                                                            <icons.printedRow
                                                                aria-hidden="true"
                                                                className="size-4"
                                                            />
                                                        </Button>
                                                    )}
                                                </span>
                                            </TableCell>
                                            <TableCell className="whitespace-normal">
                                                <Badge
                                                    variant={
                                                        figure.status ===
                                                        'rejected'
                                                            ? 'destructive'
                                                            : figure.status ===
                                                                    'pending' ||
                                                                checkedAutomatically(
                                                                    figure,
                                                                )
                                                              ? 'outline'
                                                              : 'secondary'
                                                    }
                                                >
                                                    {checkedAutomatically(
                                                        figure,
                                                    )
                                                        ? 'Checked Automatically'
                                                        : FIGURE_STATUS[
                                                              figure.status
                                                          ]}
                                                </Badge>
                                                {figure.enteredByYou &&
                                                    figure.status ===
                                                        'pending' && (
                                                        <span className="block type-meta">
                                                            Entered by you
                                                        </span>
                                                    )}
                                                {figure.reviewedBy &&
                                                    (figure.status ===
                                                        'verified' ||
                                                        figure.status ===
                                                            'rejected') && (
                                                        <span className="block type-meta">
                                                            {figure.status ===
                                                            'verified'
                                                                ? 'Verified by '
                                                                : 'Returned by '}
                                                            {figure.reviewedBy}
                                                        </span>
                                                    )}
                                                {figure.status === 'rejected' &&
                                                    figure.note && (
                                                        <p className="mt-1 type-meta break-words">
                                                            {figure.note}
                                                        </p>
                                                    )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </Fragment>
                            );
                        })}
                    </TableBody>
                </Table>
            </Surface>
            <FinanceCropDialog
                figure={cropped}
                town={report.town.value}
                year={report.year}
                checks={checks}
                onClose={() => setCropped(null)}
                onReturnFocus={() => cropTrigger.current?.focus()}
            />
            {decision && (
                <FinanceReviewDialog
                    key={decision}
                    report={report}
                    fiscalYear={fiscalYear}
                    decision={decision}
                    ids={selected}
                    onClose={() => setDecision(null)}
                    onReturnFocus={() => reviewTrigger.current?.focus()}
                    onComplete={() => {
                        setSelected([]);
                        setDecision(null);
                        setReviewing(false);
                    }}
                />
            )}
        </div>
    );
}
