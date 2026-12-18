import {
    WorkspaceFilterLayout,
    WorkspaceFilters,
    WorkspaceFilterSelect,
} from '@/components/capitol/workspace-filters';
import { Head, router } from '@inertiajs/react';
import { RowChevron, RowLink } from '@/components/row-link';
import { useEffect, useRef } from 'react';
import { Pagination } from '@/components/capitol/pagination';
import { TabRow } from '@/components/capitol/tab-row';
import { PageHeader } from '@/components/capitol/page-header';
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
import { formatCount } from '@/lib/format';
import { index, show } from '@/routes/capitol/finances';
import type { FinanceReviewList } from '@/types/finance';

const STATUS_OPTIONS = [{ value: 'pending', label: 'Pending' }];

export default function Finances({ list }: { list: FinanceReviewList }) {
    const cached = useRef(new Map<string, FinanceReviewList>());
    const cacheKey = (filters: FinanceReviewList['filters']) =>
        JSON.stringify([filters.year, filters.town, filters.status]);
    useEffect(() => {
        if (list.pagination.page === 1)
            cached.current.set(cacheKey(list.filters), list);
    }, [list]);
    const visit = (filters: FinanceReviewList['filters']) => {
        const url = index({ query: filters }).url;
        const saved = cached.current.get(cacheKey(filters));
        if (saved)
            router.push({
                url,
                props: (props) => ({ ...props, list: saved }),
                preserveState: true,
                preserveScroll: true,
            });
        else router.get(url, {}, { preserveState: true, preserveScroll: true });
    };
    const choose = (field: string, value: string) => {
        if (list.filters[field as keyof typeof list.filters] === value) return;
        visit({ ...list.filters, [field]: value === 'all' ? null : value });
    };
    const filters = [
        { key: 'town', label: 'Municipality', options: list.towns },
        { key: 'status', label: 'Status', options: STATUS_OPTIONS },
    ] as const;
    return (
        <>
            <Head title="Government Finances" />
            <PageHeader title="Government Finances" />
            <Surface padded>
                <TabRow
                    label="Report Year"
                    value={list.filters.year}
                    tabs={list.years.map((year) => ({
                        value: year.value,
                        label: year.label,
                        mono: true,
                    }))}
                    onChange={(year) => choose('year', year ?? 'all')}
                />
            </Surface>
            <WorkspaceFilterLayout
                results={
                    <section
                        aria-label="Finance reports"
                        className="flex min-w-0 flex-col gap-3"
                    >
                        <Surface footer={<Pagination data={list.pagination} />}>
                            <Table className="type-data sm:table-fixed sm:type-body">
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Municipality</TableHead>
                                        <TableHead className="text-right sm:w-20">
                                            Pending
                                        </TableHead>
                                        <TableHead className="text-right sm:w-20">
                                            Verified
                                        </TableHead>
                                        <TableHead className="text-right sm:w-20">
                                            Returned
                                        </TableHead>
                                        <TableHead className="w-8 px-1">
                                            <span className="sr-only">
                                                Open
                                            </span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {list.rows.length ? (
                                        list.rows.map((row) => (
                                            <TableRow
                                                key={row.townCode + row.year}
                                            >
                                                <TableCell className="whitespace-normal">
                                                    <RowLink
                                                        href={show({
                                                            town: row.townCode,
                                                            year: row.year,
                                                        })}
                                                    >
                                                        {row.town}
                                                    </RowLink>
                                                </TableCell>
                                                <TableCell className="text-right font-mono tabular-nums">
                                                    {formatCount(row.pending)}
                                                </TableCell>
                                                <TableCell className="text-right font-mono tabular-nums">
                                                    {formatCount(row.verified)}
                                                </TableCell>
                                                <TableCell className="text-right font-mono tabular-nums">
                                                    {formatCount(row.rejected)}
                                                </TableCell>
                                                <TableCell className="w-8 px-1">
                                                    <RowChevron />
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    ) : (
                                        <TableRow>
                                            <TableCell
                                                colSpan={5}
                                                className="py-8 text-center whitespace-normal text-muted-foreground"
                                            >
                                                No finance reports match these
                                                filters.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </Surface>
                    </section>
                }
            >
                <WorkspaceFilters>
                    {filters.map(({ key, label, options }) => (
                        <WorkspaceFilterSelect
                            key={key}
                            label={label}
                            value={list.filters[key] ?? 'all'}
                            options={options}
                            onChange={(value) => choose(key, value)}
                        />
                    ))}
                    <Button
                        variant="outline"
                        disabled={!list.filters.town && !list.filters.status}
                        onClick={() =>
                            visit({
                                year: list.filters.year,
                                town: null,
                                status: null,
                            })
                        }
                    >
                        Clear Filters
                    </Button>
                </WorkspaceFilters>
            </WorkspaceFilterLayout>
        </>
    );
}
