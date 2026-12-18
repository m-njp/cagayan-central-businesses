import { Head } from '@inertiajs/react';
import { Fragment, useEffect } from 'react';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatExactPesos } from '@/lib/performance-format';
import type { ReportDifferencesPrintout } from '@/types/finance';
import { FAMILY_LABELS, kindLabel } from '@/lib/finding-guide';
import { NOT_AVAILABLE } from '@/lib/format';

/** One report year's findings on A4 landscape paper: a table per municipality, opened from the Print dialog. */
export default function ReportDifferencesPrintoutPage({
    printout,
}: {
    printout: ReportDifferencesPrintout;
}) {
    useEffect(() => {
        // Paper is white, so the printout always uses the light theme.
        document.documentElement.classList.remove('dark');
        document.documentElement.style.colorScheme = 'light';
        window.print();
    }, []);

    return (
        <main className="mx-auto flex max-w-7xl flex-col gap-section p-panel print:max-w-none print:p-0">
            <Head title={`Report Differences ${printout.year}`} />
            <style>
                {
                    "@page { size: A4 landscape; margin: 12mm; } @media print { [data-slot='table-container'] { overflow: visible; } }"
                }
            </style>
            <h1 className="type-heading">Report Differences {printout.year}</h1>
            {printout.towns.length ? (
                printout.towns.map((town) => (
                    <section
                        key={town.townCode}
                        className="flex flex-col gap-2"
                    >
                        <h2 className="break-after-avoid type-item">
                            {town.town}
                        </h2>
                        <Table className="table-fixed">
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="w-40">
                                        Finding
                                    </TableHead>
                                    <TableHead className="w-36">Line</TableHead>
                                    <TableHead className="w-14 text-right">
                                        Year
                                    </TableHead>
                                    <TableHead>Detail</TableHead>
                                    <TableHead className="w-36 text-right">
                                        Difference
                                    </TableHead>
                                    <TableHead className="w-16">Page</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {town.items.length ? (
                                    printout.families.map((family) => {
                                        const items = town.items.filter(
                                            (item) => item.family === family,
                                        );

                                        return items.length ? (
                                            <Fragment key={family}>
                                                <TableRow data-plain>
                                                    <TableCell
                                                        colSpan={6}
                                                        className="type-item"
                                                    >
                                                        {FAMILY_LABELS[family]}
                                                    </TableCell>
                                                </TableRow>
                                                {items.map((item, position) => (
                                                    <TableRow
                                                        key={`${item.kind}${position}`}
                                                        className="break-inside-avoid"
                                                    >
                                                        <TableCell className="whitespace-normal">
                                                            {kindLabel(
                                                                item.kind,
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="whitespace-normal">
                                                            {item.line ?? (
                                                                <span className="text-muted-foreground">
                                                                    Whole
                                                                    document
                                                                </span>
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-right font-mono tabular-nums">
                                                            {item.fiscalYear ?? (
                                                                <span className="font-sans text-muted-foreground">
                                                                    N/A
                                                                </span>
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="text-sm break-words whitespace-normal">
                                                            {item.message}
                                                        </TableCell>
                                                        <TableCell className="text-right font-mono whitespace-nowrap tabular-nums">
                                                            {item.difference ===
                                                            null ? (
                                                                <span className="font-sans text-muted-foreground">
                                                                    N/A
                                                                </span>
                                                            ) : (
                                                                formatExactPesos(
                                                                    item.difference,
                                                                )
                                                            )}
                                                        </TableCell>
                                                        <TableCell className="font-mono whitespace-nowrap">
                                                            {item.sourceUrl?.includes(
                                                                '#page=',
                                                            ) ? (
                                                                item.sourceUrl.split(
                                                                    '#page=',
                                                                )[1]
                                                            ) : (
                                                                <span className="font-sans text-muted-foreground">
                                                                    N/A
                                                                </span>
                                                            )}
                                                        </TableCell>
                                                    </TableRow>
                                                ))}
                                            </Fragment>
                                        ) : null;
                                    })
                                ) : (
                                    <TableRow>
                                        <TableCell
                                            colSpan={6}
                                            className="py-4 text-center whitespace-normal text-muted-foreground"
                                        >
                                            No findings for this report.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </section>
                ))
            ) : (
                <p className="text-muted-foreground">{NOT_AVAILABLE}</p>
            )}
        </main>
    );
}
