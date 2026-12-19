import { useState } from 'react';
import { DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { FocusDialog } from '@/components/ui/focus-dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { kindLabel, plainFinding } from '@/lib/finding-guide';
import { formatExactPesos } from '@/lib/performance-format';
import { crop } from '@/routes/capitol/finances/figures';
import type { FinanceFigureRow, FinanceIssue } from '@/types/finance';

/** The printed row behind one figure, with its year headings above, drawn from the report page on demand. */
export function FinanceCropDialog({
    figure,
    town,
    year,
    checks,
    onClose,
    onReturnFocus,
}: {
    figure: FinanceFigureRow | null;
    town: string;
    year: number;
    checks: FinanceIssue[];
    onClose: () => void;
    onReturnFocus: () => void;
}) {
    const [state, setState] = useState<{
        id: string;
        status: 'loaded' | 'failed';
    } | null>(null);
    const status =
        figure && state && state.id === figure.id ? state.status : 'loading';
    // A report printed with its headings in the wrong order shows no outline; the finding says why.
    const swapped = checks.find(
        (issue) => issue.kind === 'header_years_swapped',
    );
    return (
        <FocusDialog
            open={figure !== null}
            onOpenChange={(open) => !open && onClose()}
            closeButton
            onCloseAutoFocus={(event) => {
                event.preventDefault();
                onReturnFocus();
            }}
            className="flex w-full max-w-5xl flex-col gap-3 px-4 pt-14 pb-4 sm:max-w-5xl"
        >
            {figure && (
                <>
                    <DialogTitle className="type-heading">
                        {figure.label}
                    </DialogTitle>
                    <DialogDescription className="type-body text-foreground">
                        <span className="font-mono tabular-nums">
                            {formatExactPesos(figure.value)}
                        </span>{' '}
                        for {figure.fiscalYear}
                    </DialogDescription>
                    <div className="overflow-x-auto rounded-sm border bg-background">
                        {status === 'loading' && (
                            <Skeleton className="h-24 w-full" />
                        )}
                        {status === 'failed' ? (
                            <p className="p-panel type-body">
                                The printed row could not be drawn. Open the
                                report page to check the figure.
                            </p>
                        ) : (
                            <img
                                key={figure.id}
                                src={crop.url({
                                    town,
                                    year,
                                    figure: figure.id,
                                })}
                                alt={`${figure.label} as printed on the report page`}
                                className={
                                    status === 'loaded'
                                        ? 'block h-auto w-full min-w-xl'
                                        : 'hidden'
                                }
                                onLoad={() =>
                                    setState({
                                        id: figure.id,
                                        status: 'loaded',
                                    })
                                }
                                onError={() =>
                                    setState({
                                        id: figure.id,
                                        status: 'failed',
                                    })
                                }
                            />
                        )}
                    </div>
                    {swapped && (
                        <p className="type-body">
                            <span className="type-item">
                                {kindLabel(swapped.kind)}
                            </span>{' '}
                            {plainFinding(swapped.kind) ?? swapped.message}
                        </p>
                    )}
                    {figure.sourceUrl && (
                        <a
                            href={figure.sourceUrl}
                            target="_blank"
                            rel="noreferrer"
                            className="type-body underline underline-offset-4"
                        >
                            Open the Report Page
                            <span className="sr-only">
                                {' '}
                                (opens in a new tab)
                            </span>
                        </a>
                    )}
                </>
            )}
        </FocusDialog>
    );
}
