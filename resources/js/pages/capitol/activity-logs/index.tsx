import { Head, router } from '@inertiajs/react';
import { PageHeader } from '@/components/capitol/page-header';
import { Pagination } from '@/components/capitol/pagination';
import {
    WorkspaceFilterLayout,
    WorkspaceFilters,
    WorkspaceFilterSelect,
} from '@/components/capitol/workspace-filters';
import { Surface } from '@/components/ui/surface';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatDateTime } from '@/lib/format';
import { index } from '@/routes/capitol/logs';
import type { WorkspaceTable } from '@/types/workspace';

type Log = { id: string; event: string; actor: string; occurredAt: string };

export default function ActivityLogs({
    table,
}: {
    table: WorkspaceTable<Log>;
}) {
    return (
        <>
            <Head title="Activity Logs" />
            <PageHeader title="Activity Logs" />
            <WorkspaceFilterLayout
                results={
                    <Surface footer={<Pagination data={table.pagination} />}>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Event</TableHead>
                                    <TableHead>Account</TableHead>
                                    <TableHead>Date and Time</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {table.rows.map((log) => (
                                    <TableRow key={log.id}>
                                        <TableCell>{log.event}</TableCell>
                                        <TableCell>{log.actor}</TableCell>
                                        <TableCell className="font-mono tabular-nums">
                                            {formatDateTime(log.occurredAt)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {table.rows.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={3}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No activity events match these
                                            filters.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </Surface>
                }
            >
                <WorkspaceFilters>
                    <WorkspaceFilterSelect
                        label="Event"
                        value={table.filters.event ?? 'all'}
                        options={table.categories}
                        onChange={(event) =>
                            router.get(
                                index({
                                    query: {
                                        event:
                                            event === 'all' ? undefined : event,
                                    },
                                }).url,
                                {},
                                { preserveState: true, preserveScroll: true },
                            )
                        }
                    />
                </WorkspaceFilters>
            </WorkspaceFilterLayout>
        </>
    );
}
