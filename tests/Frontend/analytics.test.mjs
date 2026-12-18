import assert from 'node:assert/strict';
import { test } from 'node:test';
import { router } from '@inertiajs/react';
import {
    latestYear,
    periodHistory,
    selectedFinance,
    selectedYear,
    selectedBusiness,
    pushFilters,
    measureCovers,
    withCoveredMeasure,
    executiveSummary,
    viewFilters,
    periodFilters,
} from '../../resources/js/lib/analytics.ts';

await test('source-only AAPSI and Appendices reports remain workbook downloads', async (t) => {
    const { registerHooks } = await import('node:module');
    const hooks = registerHooks({
        resolve(specifier, context, nextResolve) {
            if (specifier === '@/lib/format')
                return nextResolve(
                    new URL('../../resources/js/lib/format.ts', import.meta.url)
                        .href,
                    context,
                );
            return nextResolve(specifier, context);
        },
    });
    t.after(() => hooks.deregister());
    const { groupCitationReports } =
        await import('../../resources/js/lib/performance-format.ts');
    const kinds = ['aapsi_workbook', 'appendices_workbook'];
    const reports = groupCitationReports(
        kinds.map((kind) => ({
            documentKey: kind,
            kind,
            label: kind === 'aapsi_workbook' ? 'AAPSI' : 'Appendices',
            town: 'Alcala',
            fiscalYear: 2023,
            reportYear: 2023,
            page: null,
            location: null,
            url: `/source-workbooks/${kind}`,
        })),
    );
    assert.deepEqual(
        reports[0].reports.map((report) => report.links),
        kinds.map((kind) => [
            {
                href: `/source-workbooks/${kind}`,
                text: 'Download Workbook',
                page: null,
            },
        ]),
    );
});

const point = (value = '10', overrides = {}) => ({
    state: 'shown',
    value,
    comparable: false,
    change: null,
    percentageChange: null,
    comparisonYear: null,
    ...overrides,
});
const history = (rows) => ({
    metrics: [{ id: 'amount', label: 'Amount', unit: 'php', basis: 'actual' }],
    rows: rows.map(([year, observation]) => ({
        year,
        observations: { amount: observation },
    })),
    axisMaximum: '10',
    note: null,
});
const series = history([
    [2019, point()],
    [2020, point()],
    [2021, point()],
    [2022, point()],
    [2023, point()],
    [2024, point(null, { state: 'unavailable' })],
    [2025, point()],
    [2026, point(null, { state: 'unavailable' })],
]);
const filters = {
    town: 'town',
    measure: 'totals',
    period: '3y',
    presentation: 'summary',
    year: null,
    dimension: 'industry',
    group: null,
};
const catalog = {
    periods: { all: 2019, recent: 2023 },
    finances: { town: { totals: series } },
};

await test('relative periods use the latest shown year and retain missing calendar years', () => {
    assert.equal(latestYear(series), 2025);
    for (const [period, years] of [
        ['2y', [2024, 2025]],
        ['3y', [2023, 2024, 2025]],
        ['5y', [2021, 2022, 2023, 2024, 2025]],
        ['all', [2019, 2020, 2021, 2022, 2023, 2024, 2025]],
        ['recent', [2023, 2024, 2025]],
    ]) {
        assert.deepEqual(
            periodHistory(series, catalog, period).rows.map((row) => row.year),
            years,
        );
    }
    assert.equal(
        periodHistory(series, catalog, '2y').rows[0].observations.amount.state,
        'unavailable',
    );
    assert.equal(selectedFinance(catalog, filters), series);
    assert.equal(
        selectedFinance(catalog, { ...filters, town: 'missing' }),
        null,
    );
});

await test('bands count as shown and fully unavailable histories do not invent a reference year', () => {
    assert.equal(
        latestYear(history([[2025, point(null, { band: 'Under threshold' })]])),
        2025,
    );
    const empty = history([[2024, point(null, { state: 'unavailable' })]]);
    assert.equal(latestYear(empty), null);
    assert.deepEqual(periodHistory(empty, catalog, '3y'), empty);
});

await test('business counts use the business period even when finance ends earlier', () => {
    const counts = history([
        [2023, point()],
        [2024, point()],
        [2025, point()],
        [2026, point()],
    ]);
    const businessCatalog = {
        ...catalog,
        businesses: {
            townCode: 'town',
            groups: { industry: [{ value: 'industry:A' }], category: [] },
            datasets: { 'industry:A': counts },
        },
    };
    const selected = selectedBusiness(businessCatalog, {
        ...filters,
        period: '2y',
        presentation: 'trends',
    });
    assert.deepEqual(
        selected.dataset.rows.map((row) => row.year),
        [2025, 2026],
    );
    assert.deepEqual(
        selectedFinance(catalog, {
            ...filters,
            presentation: 'trends',
            period: '2y',
        }).rows.map((row) => row.year),
        [2025],
    );
    assert.equal(
        selectedBusiness(businessCatalog, { ...filters, town: 'other' }),
        null,
    );
});

await test('local history retains explicit year and resets only an incompatible group', (t) => {
    let pushed;
    t.mock.method(router, 'push', (next) => {
        pushed = next;
    });
    const current = { ...filters, year: 2024, group: 'industry:A' };
    pushFilters(
        current,
        { presentation: 'trends', dimension: 'category' },
        (query) => '?' + new URLSearchParams(query),
        (props, next) => ({ ...props, filters: next }),
    );
    const params = new URLSearchParams(pushed.url);
    assert.equal(params.get('presentation'), 'trends');
    assert.equal(params.get('year'), '2024');
    assert.equal(params.has('group'), false);
    assert.equal(pushed.props({ other: 'kept' }).other, 'kept');
    assert.equal(pushed.props({}).filters.presentation, 'trends');
    assert.equal(pushed.preserveScroll, true);
    const calls = router.push.mock.callCount();
    pushFilters(
        current,
        {},
        () => '',
        () => ({}),
    );
    assert.equal(router.push.mock.callCount(), calls);
});

await test('one selection switches classification and group together in local history', (t) => {
    const push = t.mock.method(router, 'push', () => {});
    const current = { ...filters, group: 'industry:A' };
    pushFilters(
        current,
        { dimension: 'category', group: 'category:retail' },
        (query) => '?' + new URLSearchParams(query),
        (props, next) => ({ ...props, filters: next }),
    );
    assert.equal(push.mock.callCount(), 1);
    const [visit] = push.mock.calls[0].arguments;
    const params = new URLSearchParams(visit.url);
    assert.equal(params.get('dimension'), 'category');
    assert.equal(params.get('group'), 'category:retail');
    const next = visit.props({}).filters;
    assert.equal(next.group, 'category:retail');
    assert.equal(next.dimension, 'category');
});

await test('formatting retains notes and groups deduplicated citations by report year', async () => {
    const { registerHooks } = await import('node:module');
    const hooks = registerHooks({
        resolve(specifier, context, nextResolve) {
            if (specifier === '@/lib/format')
                return nextResolve(
                    new URL('../../resources/js/lib/format.ts', import.meta.url)
                        .href,
                    context,
                );
            return nextResolve(specifier, context);
        },
    });
    const {
        changeLabel,
        observationLabel,
        observationNote,
        reasonLabel,
        citationReports,
        percentChangeLabel,
    } = await import('../../resources/js/lib/performance-format.ts');
    const change = point('15', {
        comparable: true,
        change: '5',
        percentageChange: 50,
        comparisonYear: 2024,
    });
    assert.equal(changeLabel(change, 'percent'), '+5 points');
    assert.equal(
        changeLabel({ ...change, change: '-1500000' }, 'php', true),
        '(₱1.5M)',
    );
    assert.equal(changeLabel(change, 'php'), '₱5.00');
    assert.equal(percentChangeLabel(change, 'php'), '+50%');
    assert.equal(
        percentChangeLabel({ ...change, percentageChange: -4.25 }, 'php'),
        '-4.25%',
    );
    assert.equal(percentChangeLabel(change, 'percent'), null);
    assert.equal(
        percentChangeLabel({ ...change, percentageChange: null }, 'php'),
        null,
    );
    assert.equal(
        observationLabel(point('-275749956.23'), 'php', true),
        '(₱275.75M)',
    );
    assert.equal(
        changeLabel({ ...change, comparable: false }, 'php'),
        'Not available',
    );
    assert.equal(
        changeLabel({ ...change, state: 'hidden' }, 'php'),
        'Hidden to protect individual businesses',
    );
    assert.equal(
        observationNote({
            ...change,
            restatedIn: 2025,
            coverage: { reporting: 13, total: 29, matched: 12 },
        }),
        '13 of 29 towns. Change over 12 reporting both years. Restated in the 2025 report',
    );
    assert.equal(
        observationNote(
            point(null, { state: 'unavailable', reason: 'not_collected' }),
        ),
        null,
    );
    assert.equal(
        reasonLabel(
            point(null, { state: 'unavailable', reason: 'not_collected' }),
        ),
        'The COA report for this year has not been added yet',
    );
    const source = (overrides) => ({
        kind: 'executive_summary',
        label: 'Executive Summary',
        town: 'Town',
        fiscalYear: 2024,
        reportYear: 2025,
        page: 2,
        location: 'page 2',
        url: '/finance-sources/a',
        ...overrides,
    });
    const sources = {
        a: source({}),
        b: source({ url: '/finance-sources/b' }),
        c: source({ url: '/finance-sources/a' }),
        older: source({
            reportYear: 2023,
            page: 3,
            location: 'pages 3-4',
            url: '/finance-sources/older',
        }),
        first: source({
            page: 1,
            location: 'page 1',
            url: '/finance-sources/first',
        }),
        w: source({
            kind: 'fs_workbook',
            label: 'Financial Statements',
            page: null,
            location: 'SCBAA!A12',
            url: '/finance-sources/w',
        }),
        w2: source({
            kind: 'fs_workbook',
            label: 'Financial Statements',
            page: null,
            location: 'SCBAA!A13',
            url: '/finance-sources/w',
        }),
        none: source({ kind: null, url: null }),
    };
    assert.deepEqual(
        citationReports(sources, [
            'a',
            'b',
            'c',
            'w',
            'w2',
            'none',
            'older',
            'first',
        ]),
        [
            {
                year: 2023,
                reports: [
                    {
                        key: 'Town:executive_summary',
                        label: 'Executive Summary',
                        links: [
                            {
                                href: '/finance-sources/older#page=3',
                                text: 'pp. 3-4',
                                page: 3,
                            },
                        ],
                    },
                ],
            },
            {
                year: 2025,
                reports: [
                    {
                        key: 'Town:executive_summary',
                        label: 'Executive Summary',
                        links: [
                            {
                                href: '/finance-sources/first#page=1',
                                text: 'p. 1',
                                page: 1,
                            },
                            {
                                href: '/finance-sources/a#page=2',
                                text: 'p. 2',
                                page: 2,
                            },
                        ],
                    },
                    {
                        key: 'Town:fs_workbook',
                        label: 'Financial Statements',
                        links: [
                            {
                                href: '/finance-sources/w',
                                text: 'Download Workbook',
                                page: null,
                            },
                        ],
                    },
                ],
            },
        ],
    );
    const grouped = citationReports(
        {
            first: { ...sources.a, documentKey: 'report-a' },
            duplicate: {
                ...sources.a,
                documentKey: 'report-a',
                location: 'pages 2-3',
                url: '/finance-sources/duplicate',
            },
            second: {
                ...sources.a,
                documentKey: 'report-b',
                url: '/finance-sources/second',
            },
        },
        ['first', 'duplicate', 'second'],
    );
    assert.deepEqual(
        grouped[0].reports.map((report) =>
            report.links.map((link) => link.href),
        ),
        [['/finance-sources/a#page=2'], ['/finance-sources/second#page=2']],
    );
    hooks.deregister();
});

await test('a measure that a town lacks falls back to Government Totals', () => {
    const measures = [
        { value: 'totals', label: 'Government Totals', towns: null },
        { value: 'budget', label: 'Budget Execution', towns: ['tuguegarao'] },
    ];
    const data = { ...catalog, measures };
    assert.equal(measureCovers(measures[1], 'tuguegarao'), true);
    assert.equal(measureCovers(measures[1], 'abulug'), false);
    assert.equal(measureCovers(measures[0], 'abulug'), true);
    const budget = { ...filters, town: 'tuguegarao', measure: 'budget' };
    assert.deepEqual(withCoveredMeasure(data, budget, { year: 2024 }), {
        year: 2024,
    });
    assert.deepEqual(withCoveredMeasure(data, budget, { town: 'abulug' }), {
        town: 'abulug',
        measure: 'totals',
    });
});

await test('an unavailable category keeps a meaningful year and explicit years are never replaced', () => {
    const missing = history([
        [2024, point(null, { state: 'unavailable' })],
        [2025, point(null, { state: 'unavailable' })],
    ]);
    const data = {
        ...catalog,
        finances: { town: { totals: series, detail: missing } },
    };
    assert.equal(selectedYear(data, { ...filters, measure: 'detail' }), 2025);
    assert.equal(
        selectedYear(data, { ...filters, measure: 'detail', year: 2024 }),
        2024,
    );
    assert.equal(selectedYear(data, { ...filters, town: 'missing' }), null);
});

await test('finance coverage trims uncollected outer years and expands with newly published years', () => {
    const detail = history([
        [2019, point(null, { state: 'unavailable' })],
        [2023, point('0')],
        [2024, point(null, { state: 'unavailable' })],
        [2025, point('-10')],
        [2026, point(null, { state: 'unavailable' })],
    ]);
    const data = { ...catalog, finances: { town: { totals: detail } } };
    const selection = { ...filters, presentation: 'trends', period: 'all' };
    assert.deepEqual(
        selectedFinance(data, selection).rows.map((row) => row.year),
        [2023, 2024, 2025],
    );
    detail.rows[4].observations.amount = point('20');
    assert.deepEqual(
        selectedFinance(data, selection).rows.map((row) => row.year),
        [2023, 2024, 2025, 2026],
    );
    detail.rows.forEach((row) => {
        row.observations.amount = point(null, { state: 'unavailable' });
    });
    assert.deepEqual(selectedFinance(data, selection).rows, []);
});

await test('chart segments preserve signed amounts without bridging gaps or incompatible definitions', async () => {
    const { financeChartSeries } =
        await import('../../resources/js/lib/finance-chart.ts');
    const detail = history([
        [2020, point('0')],
        [2021, point('-20', { comparable: true })],
        [2022, point(null, { state: 'unavailable' })],
        [2023, point('10')],
        [2024, point('15')],
        [2025, point('18', { comparable: true })],
    ]);
    assert.deepEqual(
        financeChartSeries(detail).map((segment) => segment.values),
        [
            [0, -20, null, null, null, null],
            [null, null, null, 10, null, null],
            [null, null, null, null, 15, 18],
        ],
    );
    assert.equal(
        financeChartSeries(history([[2025, point('12')]]))[0].values[0],
        12,
    );
    assert.deepEqual(
        financeChartSeries(history([[2025, point('12', { state: 'hidden' })]])),
        [],
    );
});

await test('finance metric and range selections use local history and skip repeated choices', (t) => {
    const calls = [];
    t.mock.method(router, 'push', (next) => calls.push(next));
    const current = {
        ...filters,
        presentation: 'trends',
        metric: null,
        period: 'all',
    };
    const url = (query) => '?' + new URLSearchParams(query);
    const props = (existing, next) => ({ ...existing, filters: next });
    pushFilters(
        current,
        { metric: 'performance.expenses', period: '5y' },
        url,
        props,
    );
    const next = calls[0].props({}).filters;
    assert.equal(next.metric, 'performance.expenses');
    assert.equal(next.period, '5y');
    assert.equal(
        new URLSearchParams(calls[0].url).get('metric'),
        'performance.expenses',
    );
    pushFilters(
        next,
        { metric: 'performance.expenses', period: '5y' },
        url,
        props,
    );
    assert.equal(calls.length, 1);
    pushFilters(next, { measure: 'budget' }, url, props);
    assert.equal(calls[1].props({}).filters.metric, null);
});

await test('All is a Charts period, so returning to the table falls back to 5Y', () => {
    assert.deepEqual(viewFilters({ ...filters, period: 'all' }, 'table'), {
        presentation: 'statement',
        period: '5y',
        year: null,
    });
    assert.equal(
        viewFilters({ ...filters, period: '3y' }, 'table').period,
        '3y',
    );
    assert.deepEqual(viewFilters({ ...filters, period: 'all' }, 'charts'), {
        presentation: 'trends',
    });
});

await test('a period chip after one fiscal year returns to the table without that year', (t) => {
    const pushed = [];
    t.mock.method(router, 'push', (next) => pushed.push(next));
    const yearly = { ...filters, presentation: 'summary', year: 2019 };
    pushFilters(
        yearly,
        periodFilters(yearly, '5y'),
        (query) => '?' + new URLSearchParams(query),
        (props, next) => ({ ...props, filters: next }),
    );
    const params = new URLSearchParams(pushed[0].url);
    assert.equal(params.get('presentation'), 'statement');
    assert.equal(params.get('period'), '5y');
    assert.equal(params.has('year'), false);
    assert.equal(pushed[0].props({}).filters.year, null);
    assert.deepEqual(
        periodFilters({ ...filters, presentation: 'trends', year: 2019 }, '3y'),
        { period: '3y', presentation: 'trends', year: null },
    );
});

await test('the Executive Summary lines up its sections under one year range in COA order', () => {
    const sections = {
        position: history([
            [2019, point(null, { state: 'unavailable' })],
            [2020, point()],
            [2021, point()],
        ]),
        totals: history([
            [2019, point()],
            [2020, point()],
            [2021, point(null, { state: 'unavailable' })],
        ]),
        budget: history([
            [2019, point(null, { state: 'unavailable' })],
            [2020, point(null, { state: 'unavailable' })],
            [2021, point(null, { state: 'unavailable' })],
        ]),
    };
    const statement = {
        periods: { all: 2019, recent: 2020 },
        measures: [
            { value: 'totals', label: 'Results of Operation', towns: null },
            { value: 'budget', label: 'Budget Execution', towns: null },
            { value: 'position', label: 'Financial Condition', towns: null },
        ],
        finances: { town: sections },
    };
    const shown = executiveSummary(statement, { ...filters, period: 'all' });

    assert.deepEqual(
        shown.map((section) => [
            section.title,
            section.history.rows.map((row) => row.year),
        ]),
        [
            ['Financial Condition', [2019, 2020, 2021]],
            ['Results of Operation', [2019, 2020, 2021]],
            ['Budget Execution', [2019, 2020, 2021]],
        ],
    );
    assert.deepEqual(
        executiveSummary(statement, {
            ...filters,
            period: '2y',
        })[0].history.rows.map((row) => row.year),
        [2020, 2021],
    );
    assert.deepEqual(
        executiveSummary(statement, { ...filters, town: 'missing' }),
        [],
    );
});
