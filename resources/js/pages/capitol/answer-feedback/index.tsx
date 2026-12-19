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
import { index } from '@/routes/capitol/answer-feedback';
import type { WorkspaceTable } from '@/types/workspace';

type Feedback = {
    id: string;
    question: string;
    answer: string;
    rating: string;
    note: string | null;
    createdAt: string;
};

export default function AnswerFeedback({
    table,
}: {
    table: WorkspaceTable<Feedback>;
}) {
    return (
        <>
            <Head title="Ask Kita Feedback" />
            <PageHeader title="Ask Kita Feedback" />
            <WorkspaceFilterLayout
                results={
                    <Surface footer={<Pagination data={table.pagination} />}>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Question</TableHead>
                                    <TableHead>Answer</TableHead>
                                    <TableHead>Rating</TableHead>
                                    <TableHead>Note</TableHead>
                                    <TableHead>Date and Time</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {table.rows.map((row) => (
                                    <TableRow key={row.id}>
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
                                            {formatDateTime(row.createdAt)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {table.rows.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No feedback matches these filters.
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
                        label="Rating"
                        value={table.filters.rating ?? 'all'}
                        options={table.categories}
                        onChange={(rating) =>
                            router.get(
                                index({
                                    query: {
                                        rating:
                                            rating === 'all'
                                                ? undefined
                                                : rating,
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
