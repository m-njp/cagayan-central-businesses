import { Head, router } from '@inertiajs/react';
import { lazy, Suspense } from 'react';
import { PageHeader } from '@/components/capitol/page-header';
import { Pagination } from '@/components/capitol/pagination';
import {
    WorkspaceFilterLayout,
    WorkspaceFilters,
    WorkspaceFilterSelect,
} from '@/components/capitol/workspace-filters';
import { Skeleton } from '@/components/ui/skeleton';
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
import { index } from '@/routes/capitol/wishes';
import type { CommunityWishSnapshot } from '@/types/economic-performance';
import type { WorkspaceTable } from '@/types/workspace';

const WishCloud = lazy(() => import('@/components/charts/wish-cloud'));

type WishCount = { town: string; category: string; count: number };

export default function CommunityWishes({
    table,
    summary,
}: {
    table: WorkspaceTable<WishCount>;
    summary: Pick<CommunityWishSnapshot, 'items' | 'townName'>;
}) {
    const choose = (field: 'town' | 'category', value: string) =>
        router.get(
            index({
                query: {
                    ...table.filters,
                    [field]: value === 'all' ? undefined : value,
                },
            }).url,
            {},
            { preserveState: true, preserveScroll: true },
        );

    return (
        <>
            <Head title="Community Wishes" />
            <PageHeader title="Community Wishes" />
            <WorkspaceFilterLayout
                results={
                    <div className="grid min-w-0 gap-4">
                        <Surface
                            footer={<Pagination data={table.pagination} />}
                        >
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Municipality</TableHead>
                                        <TableHead>Business Type</TableHead>
                                        <TableHead className="text-right">
                                            Wishes
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {table.rows.map((row) => (
                                        <TableRow
                                            key={`${row.town}:${row.category}`}
                                        >
                                            <TableCell>{row.town}</TableCell>
                                            <TableCell>
                                                {row.category}
                                            </TableCell>
                                            <TableCell className="text-right font-mono tabular-nums">
                                                {formatCount(row.count)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {table.rows.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={3}
                                                className="py-8 text-center text-muted-foreground"
                                            >
                                                No community wishes match these
                                                filters.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </Surface>
                        <Surface title="Most Requested Business Types" padded>
                            {summary.items.length ? (
                                <Suspense
                                    fallback={
                                        <Skeleton
                                            className="h-72"
                                            aria-label="Loading word cloud"
                                        />
                                    }
                                >
                                    <div className="mx-auto w-full max-w-xl">
                                        <WishCloud
                                            key={`${table.filters.town}:${table.filters.category}`}
                                            snapshot={summary}
                                        />
                                    </div>
                                </Suspense>
                            ) : (
                                <p role="status" className="type-meta">
                                    No business type wishes match these filters.
                                </p>
                            )}
                        </Surface>
                    </div>
                }
            >
                <WorkspaceFilters>
                    <WorkspaceFilterSelect
                        label="Municipality"
                        value={table.filters.town ?? 'all'}
                        options={table.towns}
                        onChange={(town) => choose('town', town)}
                    />
                    <WorkspaceFilterSelect
                        label="Business Type"
                        value={table.filters.category ?? 'all'}
                        options={table.categories}
                        onChange={(category) => choose('category', category)}
                    />
                </WorkspaceFilters>
            </WorkspaceFilterLayout>
        </>
    );
}
