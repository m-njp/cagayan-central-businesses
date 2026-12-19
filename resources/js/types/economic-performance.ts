import type { SelectOption } from '@/types/data';

export type AnalyticsFilters = {
    town: string;
    period: 'all' | 'recent' | '2y' | '3y' | '5y';
    presentation: 'statement' | 'summary' | 'trends';
    year: number | null;
    measure: string;
    dimension: 'industry' | 'category';
    group: string | null;
};

export type EconomicObservation = {
    state: 'shown' | 'unavailable' | 'hidden';
    value: string | null;
    comparable: boolean;
    change: string | null;
    percentageChange: number | null;
    comparisonYear: number | null;
    reason?:
        | 'not_published'
        | 'not_reported'
        | 'not_collected'
        | 'pending_review'
        | 'small_group'
        | 'dominance'
        | 'complementary'
        | null;
    band?: string | null;
    coverage?: { reporting: number; total: number; matched: number } | null;
    restatedIn?: number | null;
    sourceRefs?: string[];
    includesAutomatic?: boolean;
};

export type MetricUnit = 'php' | 'percent' | 'count';

export type EconomicMetric = {
    id: string;
    label: string;
    unit: MetricUnit;
};

export type FinancialHistory = {
    metrics: EconomicMetric[];
    rows: { year: number; observations: Record<string, EconomicObservation> }[];
    note: string | null;
};

export type WishAggregate = { id: string; label: string; count: number };

export type CommunityWishSnapshot = {
    townCode: string;
    townName: string;
    asOf: string;
    period: string;
    source: string;
    items: WishAggregate[];
};

type BusinessTrends = {
    townCode: string;
    groups: Record<AnalyticsFilters['dimension'], SelectOption[]>;
    datasets: Record<string, FinancialHistory>;
};

export type AnalyticsCatalog = {
    towns: SelectOption[];
    measures: AnalyticsMeasure[];
    periods: { all: number; recent: number };
    lastYear: number;
    /** Towns with signed-off figures; one absent from finances loads on first selection. */
    financeTowns: string[];
    finances: Record<string, Record<string, FinancialHistory>>;
    businesses: BusinessTrends | null;
    guide: AnalyticsGuide;
    sources: Record<string, FinanceCitation>;
};

/** One town's finances, fetched the first time it is selected. */
export type AnalyticsTownFinances = Pick<
    AnalyticsCatalog,
    'finances' | 'sources'
>;

export type EconomicPerformance = {
    catalog: AnalyticsCatalog;
    filters: AnalyticsFilters;
    wishes: Record<string, CommunityWishSnapshot>;
};

/** Town codes with a figure for the measure; null when every town has one. */
export type AnalyticsMeasure = SelectOption & { towns: string[] | null };

type MeasureDefinition = {
    id: string;
    label: string;
    meaning: string;
    why: string;
    formula: string;
};

export type AnalyticsGuide = {
    introduction: string;
    topics: {
        id: string;
        title: string;
        summary: string;
        metrics: MeasureDefinition[];
    }[];
    notes: { id: string; title: string; text: string }[];
    budgetSteps: { id: string; term: string; text: string }[];
    reasons: { id: string; text: string }[];
};

/** The one evidence entry behind a published figure; observations point to it by key. */
export type FinanceCitation = {
    documentKey?: string | null;
    kind:
        | 'executive_summary'
        | 'fs_workbook'
        | 'annex_workbook'
        | 'aapsi_workbook'
        | 'appendices_workbook'
        | null;
    label: string;
    town: string;
    fiscalYear: number;
    reportYear: number | null;
    page: number | null;
    location: string | null;
    url: string | null;
    verification?: 'person' | 'corroborated' | 'automatic' | null;
};

export type FinanceMap = {
    years: number[];
    latestYear: number | null;
    metrics: EconomicMetric[];
    observations: Record<
        string,
        Record<number, Record<string, EconomicObservation>>
    >;
    shades: Record<string, Record<number, Record<string, number>>>;
    sources: Record<string, FinanceCitation>;
};
