import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { CategoryChip } from '@/components/capitol/category-chip';
import { PageHeader } from '@/components/capitol/page-header';
import { Pagination } from '@/components/capitol/pagination';
import { TabRow } from '@/components/capitol/tab-row';
import {
    WorkspaceFilterLayout,
    WorkspaceFilters,
    WorkspaceFilterSelect,
} from '@/components/capitol/workspace-filters';
import { PermitBadge } from '@/components/registry-badges';
import { RowChevron, RowLink } from '@/components/row-link';
import { SearchField } from '@/components/search-field';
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
import { pageSearchParams } from '@/lib/navigation';
import {
    BUSINESS_STATUS_DOTS,
    BUSINESS_STATUS_LABELS,
    RECORD_STATUS,
} from '@/lib/registry';
import { create, index, show } from '@/routes/capitol/businesses';
import type { BusinessDirectory } from '@/types/workspace';

type Filter = 'barangay' | 'category' | 'type' | 'industry' | 'status';

const TABS = [null, 'submitted', 'returned', 'draft'] as const;

export default function Businesses({
    directory,
}: {
    directory: BusinessDirectory;
}) {
    const { filters } = directory;
    const [search, setSearch] = useState(filters.q ?? '');
    const byCode = Object.fromEntries(
        directory.categories.map((category) => [category.code, category]),
    );
    const active = !!(
        filters.q ||
        filters.barangay ||
        filters.category ||
        filters.type ||
        filters.industry ||
        filters.status
    );

    // Rows are paged on the server, so a change asks for the matching page.
    const go = (patch: Record<string, string | null>, replace = false) => {
        const query = Object.fromEntries(
            [...pageSearchParams(window.location.href)].filter(
                ([key]) => key !== 'page',
            ),
        );
        for (const [key, value] of Object.entries(patch)) {
            if (value) query[key] = value;
            else delete query[key];
        }
        router.get(
            index({ query }).url,
            {},
            { preserveState: true, preserveScroll: true, replace },
        );
    };
    const sortBy = (key: string) => {
        const current = filters.sort === key;
        go({
            sort: key === 'name' && !current ? null : key,
            dir: current && filters.dir === 'asc' ? 'desc' : null,
        });
    };

    useEffect(() => setSearch(filters.q ?? ''), [filters.q]);
    useEffect(() => {
        if (search === (filters.q ?? '')) return;
        const timer = setTimeout(() => go({ q: search || null }, true), 300);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const sortable = (label: string, key: string, align = '') => (
        <TableHead
            aria-sort={
                filters.sort === key
                    ? filters.dir === 'desc'
                        ? 'descending'
                        : 'ascending'
                    : 'none'
            }
            className={align}
        >
            <button
                type="button"
                onClick={() => sortBy(key)}
                className="underline-offset-2 hover:underline"
            >
                {label}
                {filters.sort === key && (
                    <span aria-hidden="true">
                        {filters.dir === 'desc' ? ' ↓' : ' ↑'}
                    </span>
                )}
            </button>
        </TableHead>
    );
    const select = (
        field: Filter,
        label: string,
        options: { value: string; label: string }[],
    ) => (
        <WorkspaceFilterSelect
            label={label}
            options={options}
            value={filters[field] ?? 'all'}
            onChange={(value) =>
                go({ [field]: value === 'all' ? null : value })
            }
        />
    );

    return (
        <>
            <Head title="Businesses" />
            <PageHeader title="Businesses">
                {directory.canAdd && (
                    <Button asChild>
                        <Link href={create()}>Add Business</Link>
                    </Button>
                )}
            </PageHeader>
            <Surface padded>
                <TabRow
                    label="Review State"
                    value={filters.record}
                    tabs={TABS.map((tab) => ({
                        value: tab,
                        label: tab ? RECORD_STATUS[tab] : 'All',
                        count: tab ? directory.recordCounts[tab] : undefined,
                    }))}
                    onChange={(record) => go({ record })}
                />
            </Surface>
            <WorkspaceFilterLayout
                results={
                    <Surface
                        footer={<Pagination data={directory.pagination} />}
                    >
                        <Table className="xl:table-fixed xl:[&_th]:whitespace-normal">
                            <TableHeader>
                                <TableRow>
                                    {sortable('Business Name', 'name')}
                                    {sortable('Business Type', 'type')}
                                    <TableHead>Category</TableHead>
                                    <TableHead>Barangay</TableHead>
                                    {sortable(
                                        'Established',
                                        'established',
                                        'text-right xl:w-24',
                                    )}
                                    <TableHead className="xl:w-32">
                                        Status
                                    </TableHead>
                                    <TableHead className="xl:w-36">
                                        Permit
                                    </TableHead>
                                    <TableHead className="w-0 px-1 xl:w-8">
                                        <span className="sr-only">Open</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {directory.rows.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={8}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            {active || filters.record
                                                ? 'No businesses match these filters.'
                                                : 'No registered businesses yet.'}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {directory.rows.map((row) => (
                                    <TableRow key={row.publicId}>
                                        <TableCell
                                            className="max-w-64 truncate"
                                            title={row.name}
                                        >
                                            <RowLink href={show(row.publicId)}>
                                                {row.name}
                                            </RowLink>
                                        </TableCell>
                                        <TableCell
                                            className="max-w-48 truncate"
                                            title={row.type}
                                        >
                                            {row.type}
                                        </TableCell>
                                        <TableCell>
                                            {byCode[row.category] && (
                                                <CategoryChip
                                                    name={
                                                        byCode[row.category]
                                                            .name
                                                    }
                                                    color={
                                                        byCode[row.category]
                                                            .color
                                                    }
                                                    singleLine
                                                />
                                            )}
                                        </TableCell>
                                        <TableCell
                                            className="max-w-48 truncate"
                                            title={row.barangay}
                                        >
                                            {row.barangay}
                                        </TableCell>
                                        <TableCell className="text-right font-mono tabular-nums">
                                            {row.yearEstablished}
                                        </TableCell>
                                        <TableCell>
                                            {row.status && (
                                                <span className="inline-flex items-center gap-1.5 type-meta">
                                                    <span
                                                        className={`size-2 rounded-full ${BUSINESS_STATUS_DOTS[row.status] ?? ''}`}
                                                        aria-hidden="true"
                                                    />
                                                    {BUSINESS_STATUS_LABELS[
                                                        row.status
                                                    ] ?? row.status}
                                                </span>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <PermitBadge
                                                status={row.permitStatus}
                                            />
                                        </TableCell>
                                        <TableCell className="w-0 px-1">
                                            <RowChevron />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </Surface>
                }
            >
                <WorkspaceFilters
                    toolbar={
                        <SearchField
                            label="Search Businesses"
                            value={search}
                            onChange={setSearch}
                            expandedClassName="w-36 sm:w-36"
                            compact
                        />
                    }
                >
                    {select('barangay', 'Barangay', directory.barangays)}
                    {select(
                        'category',
                        'Category',
                        directory.categories.map((category) => ({
                            value: category.code,
                            label: category.name,
                        })),
                    )}
                    {select('type', 'Business Type', directory.types)}
                    {select('industry', 'Industry', directory.industries)}
                    {select('status', 'Status', directory.statuses)}
                    {active && (
                        <Button
                            variant="ghost"
                            onClick={() => {
                                setSearch('');
                                go({
                                    q: null,
                                    barangay: null,
                                    category: null,
                                    type: null,
                                    industry: null,
                                    status: null,
                                });
                            }}
                        >
                            Clear Filters
                        </Button>
                    )}
                </WorkspaceFilters>
            </WorkspaceFilterLayout>
        </>
    );
}
