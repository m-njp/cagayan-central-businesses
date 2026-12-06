import { Head } from '@inertiajs/react';
import { PageHeader } from '@/components/capitol/page-header';
import { WorkspaceTable } from '@/components/capitol/workspace-table';
import type { WorkspaceTable as Data } from '@/types/workspace';

export default function AnswerFeedback({ table }: { table: Data }) {
    return (
        <>
            <Head title="Ask Kita Feedback" />
            <PageHeader title="Ask Kita Feedback" />
            <WorkspaceTable data={table} kind="feedback" />
        </>
    );
}
