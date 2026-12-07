<?php

namespace App\Services;

use App\Data\AskBusinessCounts;
use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskFinanceContext;
use App\Data\AskWishes;
use App\Queries\AskBusinessCountsQuery;
use App\Queries\AskFinanceContextQuery;
use App\Queries\AskWishesQuery;

/**
 * Defines and executes the five read-only, server-validated PHP tools offered to gpt-oss-120b. The model selects tools
 * and parameters; PHP validates every town, finance line, year and category against Postgres and enforces privacy rules.
 */
final class AskTools
{
    public function __construct(
        private readonly AskFigureIntent $intent,
        private readonly AskFinanceContextQuery $finance,
        private readonly AskBusinessCountsQuery $businesses,
        private readonly AskWishesQuery $wishes,
        private readonly AskRetriever $retriever,
        private readonly AskContextBuilder $context,
        private readonly FinanceYears $financeYears,
    ) {}

    /** @return list<array<string, mixed>> */
    public function schemas(): array
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();
        $lines = [
            'performance.revenue',
            'performance.expenses',
            'performance.surplus',
            'position.assets',
            'position.liabilities',
            'position.equity',
            'budget.appropriations_current',
            'budget.allotments_current',
            'budget.allotments_continuing',
            'budget.obligations_current',
            'budget.obligations_continuing',
        ];

        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_town_finances',
                    'description' => "Fetch verified COA government finances (FY{$first} to FY{$last}) for one or more named municipalities/cities in Cagayan, or Sum of Reporting Towns.",
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'towns' => [
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                                'description' => 'Municipality/city names (e.g. ["Tuguegarao City", "Aparri"]). Leave empty for Sum of Reporting Towns.',
                            ],
                            'lines' => [
                                'type' => 'array',
                                'items' => ['type' => 'string', 'enum' => $lines],
                                'description' => 'COA finance lines. Omit for Income, Expenses and Net Income.',
                            ],
                            'from_year' => ['type' => 'integer', 'description' => "Start fiscal year ({$first} to {$last})."],
                            'to_year' => ['type' => 'integer', 'description' => "End fiscal year ({$first} to {$last})."],
                            'all_years' => ['type' => 'boolean', 'description' => "Set true to load all verified years (FY{$first} to FY{$last})."],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'rank_or_filter_towns',
                    'description' => "Rank or filter all 29 Cagayan municipalities and Tuguegarao City on a COA finance line for one fiscal year (FY{$first} to FY{$last}), with SQL average, median and counts.",
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'line' => ['type' => 'string', 'enum' => $lines, 'description' => 'Finance line to rank or filter by.'],
                            'year' => ['type' => 'integer', 'description' => "Fiscal year ({$first} to {$last}); defaults to {$last}."],
                            'sort_by' => ['type' => 'string', 'enum' => ['value', 'change', 'percent_change'], 'description' => 'Sort by absolute peso amount, peso YoY change, or percent YoY growth.'],
                            'direction' => ['type' => 'string', 'enum' => ['desc', 'asc'], 'description' => 'desc for highest/fastest; asc for lowest/smallest/deepest deficit.'],
                            'filter' => ['type' => 'string', 'enum' => ['all', 'deficit', 'surplus', 'increased', 'decreased'], 'description' => 'Filter reporting towns by condition.'],
                        ],
                        'required' => ['line'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_business_trends',
                    'description' => 'Fetch approved business counts (Active, New, Closed; counts only, never sales) and multi-year trends by PSIC Industry, Business Category, Business Type, Barangay or Town.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'group_by' => ['type' => 'string', 'enum' => ['category', 'industry', 'type', 'barangay', 'town'], 'description' => 'Dimension to group business counts or trends by.'],
                            'trends' => ['type' => 'boolean', 'description' => 'Set true for multi-year trends across years; false for a single-year snapshot.'],
                            'towns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional municipality filter.'],
                            'categories' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Optional Business Category names (e.g. ["Food and Beverage"]).'],
                            'industry' => ['type' => 'string', 'description' => 'Optional PSIC industry section letter or keyword (e.g. "Retail", "Accommodation", "G").'],
                            'year' => ['type' => 'integer', 'description' => 'Optional year for snapshot mode.'],
                            'sort_by' => ['type' => 'string', 'enum' => ['active', 'new', 'closed', 'growth'], 'description' => 'Sort rows by active count, new openings, closures, or multi-year growth.'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_community_wishes',
                    'description' => 'Fetch public aggregate counts from the Home Business Wish Word Cloud (what business types and brands residents wish for). Always call this when asked what businesses to start, what residents want, or about the Word Cloud.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'kind' => ['type' => 'string', 'enum' => ['all', 'type', 'specific'], 'description' => 'Filter to general business types, specific brands, or all.'],
                            'limit' => ['type' => 'integer', 'description' => 'Maximum wish items to return (default 15).'],
                        ],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name' => 'search_knowledge',
                    'description' => 'Search Kita public knowledge (how to use pages, COA/accounting glossary terms, Business Categories, PSIC industries, privacy policy, starting a business).',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'query' => ['type' => 'string', 'description' => 'Concise search query in English or Filipino.'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Executes a batch of model tool calls safely, collecting structured SQL state for tables, sources and verification.
     *
     * @param  list<array{id: string, name: string, arguments: array<string, mixed>}>  $calls
     * @return array{
     *     messages: list<array{role: string, tool_call_id: string, content: string}>,
     *     entries: list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}>,
     *     finance: ?AskFinanceContext,
     *     figures: ?AskFigureQuestion,
     *     counts: ?AskBusinessCounts,
     *     business: ?AskBusinessQuestion,
     *     wishes: ?AskWishes
     * }
     */
    public function execute(array $calls, bool $exact): array
    {
        $messages = [];
        $entries = [];
        $finance = null;
        $figures = null;
        $counts = null;
        $business = null;
        $wishes = null;

        foreach (array_slice($calls, 0, 4) as $call) {
            $args = $call['arguments'];
            $resultText = match ($call['name']) {
                'get_town_finances' => $this->runTownFinances($args, $exact, $finance, $figures),
                'rank_or_filter_towns' => $this->runRankOrFilter($args, $exact, $finance, $figures),
                'get_business_trends' => $this->runBusinessTrends($args, $counts, $business),
                'get_community_wishes' => $this->runCommunityWishes($args, $wishes),
                'search_knowledge' => $this->runSearchKnowledge($args, $entries),
                default => 'Unknown tool.',
            };

            $messages[] = [
                'role' => 'tool',
                'tool_call_id' => $call['id'],
                'content' => $resultText,
            ];
        }

        return [
            'messages' => $messages,
            'entries' => $entries,
            'finance' => $finance,
            'figures' => $figures,
            'counts' => $counts,
            'business' => $business,
            'wishes' => $wishes,
        ];
    }

    /** @param  array<string, mixed>  $args */
    private function runTownFinances(array $args, bool $exact, ?AskFinanceContext &$finance, ?AskFigureQuestion &$figures): string
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();
        $townIds = $this->intent->resolveTownIds($this->stringList($args['towns'] ?? []));
        $lineCodes = $this->intent->resolveLineCodes($this->stringList($args['lines'] ?? []));

        if ($lineCodes === []) {
            $lineCodes = config('cagayan.ask.figure_default_lines');
        }

        $allYears = (bool) ($args['all_years'] ?? false);
        $rawFrom = isset($args['from_year']) && is_numeric($args['from_year']) ? (int) $args['from_year'] : null;
        $rawTo = isset($args['to_year']) && is_numeric($args['to_year']) ? (int) $args['to_year'] : null;

        if (($rawFrom !== null && ($rawFrom < $first || $rawFrom > $last)) && ($rawTo === null || $rawTo < $first || $rawTo > $last)) {
            return "NO VERIFIED DATA: Kita holds verified government finance figures from FY{$first} to FY{$last} only.";
        }

        if ($allYears) {
            $from = $first;
            $to = $last;
        } elseif ($rawFrom !== null && $rawTo !== null) {
            $from = max($first, min($last, min($rawFrom, $rawTo)));
            $to = max($first, min($last, max($rawFrom, $rawTo)));
        } elseif ($rawFrom !== null) {
            $from = max($first, min($last, $rawFrom));
            $to = min($last, $from + (int) config('cagayan.ask.follow_years'));
        } elseif ($rawTo !== null) {
            $to = max($first, min($last, $rawTo));
            $from = max($first, $to - (int) config('cagayan.ask.default_years') + 1);
        } else {
            $from = max($first, $last - (int) config('cagayan.ask.default_years') + 1);
            $to = $last;
        }

        $figures = new AskFigureQuestion(
            townIds: $townIds,
            lineCodes: $lineCodes,
            fromYear: $from,
            toYear: $to,
            namedSpan: ($rawFrom !== null && $rawTo !== null && $from !== $to) || $allYears,
            ranking: false,
            allYears: $allYears,
        );
        $finance = $this->finance->get($figures);

        return $this->context->build([], $finance, null, null, [], $exact);
    }

    /** @param  array<string, mixed>  $args */
    private function runRankOrFilter(array $args, bool $exact, ?AskFinanceContext &$finance, ?AskFigureQuestion &$figures): string
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();
        $lineCodes = $this->intent->resolveLineCodes(isset($args['line']) && is_string($args['line']) ? [$args['line']] : []);

        if ($lineCodes === []) {
            $lineCodes = ['performance.revenue'];
        }

        $rawYear = isset($args['year']) && is_numeric($args['year']) ? (int) $args['year'] : $last;

        if ($rawYear < $first || $rawYear > $last) {
            return "NO VERIFIED DATA: Kita holds verified government finance figures from FY{$first} to FY{$last}. FY{$rawYear} is not published yet.";
        }

        $sortBy = in_array($args['sort_by'] ?? 'value', ['value', 'change', 'percent_change'], true) ? (string) $args['sort_by'] : 'value';
        $direction = ($args['direction'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $filter = in_array($args['filter'] ?? 'all', ['all', 'deficit', 'surplus', 'increased', 'decreased'], true) ? (string) $args['filter'] : 'all';

        $figures = new AskFigureQuestion(
            townIds: [],
            lineCodes: [$lineCodes[0]],
            fromYear: $rawYear,
            toYear: $rawYear,
            namedSpan: false,
            ranking: true,
            sortBy: $sortBy,
            sortDirection: $direction,
            filter: $filter,
        );
        $finance = $this->finance->get($figures);

        return $this->context->build([], $finance, null, null, [], $exact);
    }

    /**
     * @param  array<string, mixed>  $args
     *
     * @param-out AskBusinessQuestion  $business
     */
    private function runBusinessTrends(array $args, ?AskBusinessCounts &$counts, ?AskBusinessQuestion &$business): string
    {
        $groupBy = in_array($args['group_by'] ?? 'category', ['category', 'industry', 'type', 'barangay', 'town'], true)
            ? (string) $args['group_by']
            : 'category';
        $trends = (bool) ($args['trends'] ?? false);
        $townIds = $this->intent->resolveTownIds($this->stringList($args['towns'] ?? []));
        $categoryIds = $this->intent->resolveCategoryIds($this->stringList($args['categories'] ?? []));
        $industry = isset($args['industry']) && is_string($args['industry']) && trim($args['industry']) !== '' ? trim($args['industry']) : null;
        $year = isset($args['year']) && is_numeric($args['year']) ? (int) $args['year'] : null;
        $sortBy = in_array($args['sort_by'] ?? 'active', ['active', 'new', 'closed', 'growth'], true) ? (string) $args['sort_by'] : 'active';

        $business = new AskBusinessQuestion(
            townIds: $townIds,
            categoryIds: $categoryIds,
            year: $year,
            ranking: $groupBy === 'town' || $sortBy !== 'active',
            groupBy: $groupBy,
            trends: $trends,
            industry: $industry,
            sortBy: $sortBy,
        );
        $counts = $this->businesses->get($business);

        if ($counts === null || ($counts->rows === [] && $counts->series === [])) {
            return 'NO BUSINESS COUNTS: Kita does not have business count or trend records loaded for that query right now (business registry records are off unless simulated presentation records are enabled).';
        }

        return $this->context->build([], null, $counts, null, [], false);
    }

    /** @param  array<string, mixed>  $args */
    private function runCommunityWishes(array $args, ?AskWishes &$wishes): string
    {
        $kind = in_array($args['kind'] ?? 'all', ['all', 'type', 'specific'], true) ? (string) $args['kind'] : 'all';
        $limit = isset($args['limit']) && is_numeric($args['limit']) ? (int) $args['limit'] : 15;
        $wishes = $this->wishes->get($kind, $limit);

        if ($wishes === null || $wishes->items === []) {
            return 'NO COMMUNITY WISHES: No public Business Wish Word Cloud data is loaded right now.';
        }

        return $this->context->build([], null, null, $wishes, [], false);
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string, topic: string}>  $entries
     */
    private function runSearchKnowledge(array $args, array &$entries): string
    {
        $query = trim((string) ($args['query'] ?? ''));

        if ($query === '') {
            return 'NO KNOWLEDGE MATCHES.';
        }

        $reading = $this->intent->reading($query);
        $found = $this->retriever->retrieve($query, null, $this->retriever->glossaryByTitles($reading->terms), true);
        $seen = array_flip(array_column($entries, 'title'));

        foreach ($found as $entry) {
            if (! isset($seen[$entry['title']])) {
                $entries[] = $entry;
                $seen[$entry['title']] = true;
            }
        }

        if ($found === []) {
            return 'NO KNOWLEDGE MATCHES.';
        }

        return $this->context->build($found, null, null, null, [], false);
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(fn (mixed $item): string => is_string($item) ? trim($item) : '', $value), fn (string $s): bool => $s !== ''));
    }
}
