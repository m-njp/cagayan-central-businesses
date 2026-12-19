// Mirrors of the finance review Data objects in app/Data, field for field.
import type { SelectOption } from '@/types/data';
import type { Pagination } from '@/types/workspace';

type FinanceReportRow = {
    townCode: string;
    town: string;
    year: number;
    pending: number;
    verified: number;
    rejected: number;
};

export type FinanceReviewList = {
    rows: FinanceReportRow[];
    pagination: Pagination;
    towns: SelectOption[];
    years: SelectOption[];
    filters: {
        town: string | null;
        year: string | null;
        status: string | null;
    };
};

type FinanceFigureStatus = 'pending' | 'verified' | 'rejected' | 'superseded';

export type FinanceFigureRow = {
    id: string;
    label: string;
    fiscalYear: number;
    basis: 'actual' | 'budget_final';
    value: string;
    source: string;
    location: string | null;
    status: FinanceFigureStatus;
    verification: 'person' | 'corroborated' | 'automatic' | null;
    enteredByYou: boolean;
    reviewedBy: string | null;
    note: string | null;
    group: string;
    groupLabel: string;
    sourceUrl: string | null;
    line: string;
    croppable: boolean;
};

export type FinanceIssue = {
    severity: 'error' | 'warning';
    kind: string;
    message: string;
    line: string;
    fiscalYear: number | null;
};

type FinanceDocumentLink = {
    kind: string;
    label: string;
    available: boolean;
    sourceUrl: string | null;
};

export type FinanceUploadRow = {
    id: string;
    name: string;
    status: 'queued' | 'running' | 'done' | 'failed';
    statusLabel: string;
    figures: number;
    uploadedAt: string;
    removable: boolean;
};

export type FinanceUploadTask = {
    id: string;
    name: string;
    status: FinanceUploadRow['status'];
    saved: number;
    message: string | null;
    pollMs: number;
    notAccepted: boolean;
    // Only what the parsing overlay reads; the server snapshot carries more.
    progress: {
        attempt: string;
        current: number | null;
        total: number | null;
        found: number | null;
        confidence?: number | null;
        startedAt: string | null;
        updatedAt: string;
        finishedAt: string | null;
        rows: {
            line: string;
            label: string;
            value: string;
            location: string;
        }[];
        issues: { severity: string }[];
        activity: {
            sequence: number;
            kind: 'stage' | 'scan' | 'figure' | 'issue';
            line?: string;
            message: string;
            location: string | null;
            at: string;
        }[];
    };
};

export type FinanceReport = {
    town: SelectOption;
    year: number;
    canReview: boolean;
    figures: FinanceFigureRow[];
    issues: FinanceIssue[];
    documents: FinanceDocumentLink[];
    lines: (SelectOption & {
        group: string;
        groupLabel: string;
    })[];
    entryYears: number[];
    cells: {
        line: string;
        fiscalYear: number;
        basis: 'actual' | 'budget_final';
        value: string;
        status: FinanceFigureStatus;
    }[];
    uploads: FinanceUploadRow[];
    uploadKinds: SelectOption[];
    limits: {
        noteMax: number;
        reviewBatchMax: number;
        changesMax: number;
    };
};

export type ReportDifferenceFamily = 'report' | 'between_reports' | 'reading';

export type ReportDifferenceCell = {
    report: number;
    between: number;
    reading: number;
    pending: number;
};

export type ReportDifferences = {
    years: number[];
    rows: {
        townCode: string;
        town: string;
        cells: Record<string, ReportDifferenceCell | null>;
    }[];
};

type ReportDifferenceItem = {
    document: string;
    family: ReportDifferenceFamily;
    severity: 'error' | 'warning' | 'info';
    kind: string;
    line: string | null;
    fiscalYear: number | null;
    message: string;
    /** Printed less expected, a decimal string. */
    difference: string | null;
    sourceUrl: string | null;
};

export type ReportDifferencesPrintout = {
    year: number;
    families: ReportDifferenceFamily[];
    towns: { townCode: string; town: string; items: ReportDifferenceItem[] }[];
};

export type ReportDifferenceDetail = {
    townCode: string;
    town: string;
    year: number;
    /** Every document of the report that can be opened (PDF) or downloaded (workbook). */
    sources: { label: string; url: string }[];
    pending: number;
    verified: number;
    corroborated: number;
    items: ReportDifferenceItem[];
};
