import {
    WorkspaceFilterLayout,
    WorkspaceFilters,
    WorkspaceFilterSelect,
} from '@/components/capitol/workspace-filters';
import { router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Pagination } from '@/components/capitol/pagination';
import { Surface } from '@/components/ui/surface';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatCount, formatDateTime } from '@/lib/format';
import { index as wishes } from '@/routes/capitol/wishes';
import { index as logs } from '@/routes/capitol/logs';
import { index as answerFeedback } from '@/routes/capitol/answer-feedback';
import type { WorkspaceTable as Data } from '@/types/workspace';

export function WorkspaceTable({
    data,
    kind,
    afterTable,
}: {
    data: Data;
    kind: 'wishes' | 'logs' | 'feedback';
    afterTable?: ReactNode;
}) {
    const choose = (field: string, value: string) => {
        const filters = {
            ...data.filters,
            [field]: value === 'all' ? undefined : value,
        };
        router.get(
            { wishes, logs, feedback: answerFeedback }[kind]({ query: filters })
                .url,
            {},
            { preserveState: true, preserveScroll: true },
        );
    };
    const columns = {
        wishes: ['Municipality', 'Business Type', 'Wishes'],
        logs: ['Event', 'Account', 'Date and Time'],
        feedback: ['Question', 'Answer', 'Rating', 'Note', 'Date and Time'],
    }[kind];
    const filters =
        kind === 'feedback'
            ? [{ key: 'rating', label: 'Rating', options: data.categories }]
            : kind === 'wishes'
              ? [
                    { key: 'town', label: 'Municipality', options: data.towns },
                    {
                        key: 'category',
                        label: 'Business Type',
                        options: data.categories,
                    },
                ]
              : [{ key: 'event', label: 'Event', options: data.categories }];

    const table = (
        <Surface footer={<Pagination data={data.pagination} />}>
            <Table>
                <TableHeader>
                    <TableRow>
                        {columns.map((column, i) => (
                            <TableHead
                                key={column}
                                className={
                                    kind === 'wishes' && i === 2
                                        ? 'text-right'
                                        : ''
                                }
                            >
                                {column}
                            </TableHead>
                        ))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {data.rows.length ? (
                        data.rows.map((row, i) => (
                            <TableRow key={String(row.id ?? i)}>
                                {kind === 'feedback' ? (
                                    <>
                                        <TableCell className="max-w-56 align-top whitespace-normal">
                                            {row.question}
                                        </TableCell>
                                        <TableCell className="max-w-md align-top whitespace-pre-line">
                                            {row.answer}
                                        </TableCell>
                                        <TableCell className="align-top">
                                            {row.rating}
                                        </TableCell>
                                        <TableCell className="max-w-56 align-top whitespace-normal text-muted-foreground">
                                            {row.note ?? 'No note'}
                                        </TableCell>
                                        <TableCell className="align-top font-mono tabular-nums">
                                            {formatDateTime(
                                                String(row.createdAt),
                                            )}
                                        </TableCell>
                                    </>
                                ) : kind === 'wishes' ? (
                                    <>
                                        <TableCell>{row.town}</TableCell>
                                        <TableCell>{row.category}</TableCell>
                                        <TableCell className="text-right font-mono tabular-nums">
                                            {formatCount(Number(row.count))}
                                        </TableCell>
                                    </>
                                ) : (
                                    <>
                                        <TableCell>{row.event}</TableCell>
                                        <TableCell>{row.actor}</TableCell>
                                        <TableCell className="font-mono tabular-nums">
                                            {formatDateTime(
                                                String(row.occurredAt),
                                            )}
                                        </TableCell>
                                    </>
                                )}
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell
                                colSpan={columns.length}
                                className="py-8 text-center text-muted-foreground"
                            >
                                {
                                    {
                                        wishes: 'No community wishes match these filters.',
                                        logs: 'No activity events match these filters.',
                                        feedback:
                                            'No feedback matches these filters.',
                                    }[kind]
                                }
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
        </Surface>
    );

    return (
        <WorkspaceFilterLayout
            results={
                <div className="grid min-w-0 gap-4">
                    {table}
                    {afterTable}
                </div>
            }
        >
            <WorkspaceFilters>
                {filters.map(({ key, label, options }) => (
                    <WorkspaceFilterSelect
                        key={key}
                        label={label}
                        value={data.filters[key] ?? 'all'}
                        options={options}
                        onChange={(value) => choose(key, value)}
                    />
                ))}
            </WorkspaceFilters>
        </WorkspaceFilterLayout>
    );
}
