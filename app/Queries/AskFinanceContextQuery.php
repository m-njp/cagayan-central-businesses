<?php

namespace App\Queries;

use App\Data\AskFigureQuestion;
use App\Data\AskFigureRow;
use App\Data\AskFigureSpan;
use App\Data\AskFinanceContext;
use App\Data\AskFinanceSummary;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The verified figures an Ask Kita answer may quote. Everything comes from stats_finance_year, which holds signed-off
 * figures only, so a pending figure can never reach an answer. Changes, ranks, spans and province summary statistics
 * are computed here in SQL (metrics.md M26, M27).
 */
final class AskFinanceContextQuery
{
    private const string RANKED_LINE = 'performance.revenue';

    private const string SUM_LABEL = 'Sum of Reporting Towns';

    public function get(AskFigureQuestion $question): AskFinanceContext
    {
        $rows = array_values($this->rows($question)->map(fn (stdClass $row): AskFigureRow => new AskFigureRow(
            town: $row->town ?? self::SUM_LABEL,
            line: $row->line,
            fiscalYear: (int) $row->fiscal_year,
            value: $row->value,
            change: $row->change,
            percentChange: $row->percent_change,
            comparable: (bool) $row->comparable,
            restatedIn: $row->restated_in === null ? null : (int) $row->restated_in,
            rank: $row->line_rank === null ? null : (int) $row->line_rank,
            rankedOf: $row->ranked_of === null ? null : (int) $row->ranked_of,
            reportingTowns: $row->reporting_towns === null ? null : (int) $row->reporting_towns,
            totalTowns: $row->total_towns === null ? null : (int) $row->total_towns,
            sourceUrl: $this->sourceUrl($row->figure_id, $row->location),
        ))->all());

        return new AskFinanceContext(
            question: $question,
            rows: $rows,
            spans: $this->spans($question),
            notAvailable: $this->notAvailable($question, $rows),
            summaries: $this->summaries($question),
        );
    }

    /** @return Collection<int, stdClass> */
    private function rows(AskFigureQuestion $question): Collection
    {
        $rankBy = $question->ranking ? match ($question->sortBy) {
            'change' => 'coalesce(change, 0)',
            'percent_change' => 'coalesce(percent_change, 0)',
            default => 'value',
        } : 'value';
        $direction = $question->sortDirection === 'asc' ? 'asc' : 'desc';

        // Income always keeps its M26 Income rank; ranking queries also compute rank for the requested line.
        $ranked = DB::table('stats_finance_year')
            ->select('*')
            ->selectRaw(
                $question->ranking
                    ? "case when municipality_id is not null then rank() over (partition by metric, fiscal_year, municipality_id is null order by {$rankBy} {$direction}) end as line_rank"
                    : 'case when municipality_id is not null and metric = ? then rank() over (partition by metric, fiscal_year, municipality_id is null order by value desc) end as line_rank',
                $question->ranking ? [] : [self::RANKED_LINE],
            )
            ->selectRaw(
                $question->ranking
                    ? 'case when municipality_id is not null then count(*) over (partition by metric, fiscal_year, municipality_id is null) end as ranked_of'
                    : 'case when municipality_id is not null and metric = ? then count(*) over (partition by metric, fiscal_year, municipality_id is null) end as ranked_of',
                $question->ranking ? [] : [self::RANKED_LINE],
            )
            ->whereIn('metric', $question->lineCodes)
            ->whereBetween('fiscal_year', [$question->fromYear, $question->toYear]);

        $query = DB::query()->fromSub($ranked, 'r')
            ->join('finance_lines as l', 'l.code', '=', 'r.metric')
            ->leftJoin('municipalities as m', 'm.id', '=', 'r.municipality_id')
            ->leftJoin('finance_figures as f', function ($join): void {
                $join->on('f.municipality_id', '=', 'r.municipality_id')
                    ->on('f.fiscal_year', '=', 'r.fiscal_year')
                    ->on('f.line_code', '=', 'r.metric')
                    ->where('f.basis', 'actual')
                    ->where('f.status', 'verified')
                    ->whereExists(fn (Builder $document) => $document->from('finance_documents as d')
                        ->whereColumn('d.id', 'f.finance_document_id')
                        ->where('d.availability', 'available')
                        ->whereNotNull('d.file'));
            })
            ->where(function (Builder $scope) use ($question): void {
                $scope->whereIn('r.municipality_id', $question->townIds)->orWhereNull('r.municipality_id');

                if ($question->ranking) {
                    $scope->orWhere('r.fiscal_year', $question->toYear);
                }
            });

        if ($question->filter !== 'all') {
            $query->where(function (Builder $filtered) use ($question): void {
                $filtered->whereNull('r.municipality_id')->orWhere(function (Builder $town) use ($question): void {
                    match ($question->filter) {
                        'deficit' => $town->where('r.value', '<', 0),
                        'surplus' => $town->where('r.value', '>', 0),
                        'increased' => $town->where('r.comparable', true)->where('r.change', '>', 0),
                        'decreased' => $town->where('r.comparable', true)->where('r.change', '<', 0),
                        default => null,
                    };
                });
            });
        }

        $orderExpr = match ($question->sortBy) {
            'change' => "r.change {$direction} nulls last",
            'percent_change' => "r.percent_change {$direction} nulls last",
            default => $question->ranking ? "r.value {$direction}" : 'r.line_rank asc nulls last',
        };

        return $query
            ->orderBy('l.sort')->orderByRaw('r.municipality_id is not null')->orderBy('r.fiscal_year')
            ->orderByRaw($orderExpr)->orderBy('m.name')
            ->get([
                'm.name as town', 'l.label as line', 'r.fiscal_year', 'r.value', 'r.change', 'r.percent_change',
                'r.comparable', 'r.restated_in', 'r.line_rank', 'r.ranked_of', 'r.reporting_towns', 'r.total_towns',
                'f.public_id as figure_id', 'f.location',
            ]);
    }

    /**
     * SQL-computed province summary statistics (average, median, deficit/surplus/growth counts) for ranking and
     * province-wide questions so the model never guesses aggregates over 29 towns.
     *
     * @return list<AskFinanceSummary>
     */
    private function summaries(AskFigureQuestion $question): array
    {
        if (! $question->ranking && $question->townIds !== []) {
            return [];
        }

        $from = $question->ranking ? $question->toYear : $question->fromYear;

        return array_values(DB::table('stats_finance_year as s')
            ->join('finance_lines as l', 'l.code', '=', 's.metric')
            ->whereNotNull('s.municipality_id')
            ->whereIn('s.metric', $question->lineCodes)
            ->whereBetween('s.fiscal_year', [$from, $question->toYear])
            ->groupBy('l.label', 'l.sort', 's.fiscal_year')
            ->orderBy('l.sort')->orderBy('s.fiscal_year')
            ->selectRaw(<<<'SQL'
                l.label as line,
                s.fiscal_year,
                count(*) as reporting_count,
                round(avg(s.value), 2)::numeric(20,2) as average,
                round((percentile_cont(0.5) within group (order by s.value))::numeric, 2)::numeric(20,2) as median,
                count(*) filter (where s.value > 0) as positive_count,
                count(*) filter (where s.value < 0) as negative_count,
                count(*) filter (where s.comparable and s.change > 0) as increased_count,
                count(*) filter (where s.comparable and s.change < 0) as decreased_count
                SQL)
            ->get()
            ->map(fn (stdClass $row): AskFinanceSummary => new AskFinanceSummary(
                line: (string) $row->line,
                fiscalYear: (int) $row->fiscal_year,
                reportingCount: (int) $row->reporting_count,
                average: $row->average === null ? null : (string) $row->average,
                median: $row->median === null ? null : (string) $row->median,
                positiveCount: (int) $row->positive_count,
                negativeCount: (int) $row->negative_count,
                increasedCount: (int) $row->increased_count,
                decreasedCount: (int) $row->decreased_count,
            ))->all());
    }

    /**
     * Change between the first and last named year of each named town and line, when both are published with the
     * same definition. Spans skip the Sum of Reporting Towns, whose coverage can differ between the two years.
     *
     * @return list<AskFigureSpan>
     */
    private function spans(AskFigureQuestion $question): array
    {
        if (! $question->namedSpan || $question->townIds === []) {
            return [];
        }

        return array_values(DB::table('stats_finance_year as a')
            ->join('stats_finance_year as b', function ($join) use ($question): void {
                $join->on('b.municipality_id', '=', 'a.municipality_id')
                    ->on('b.metric', '=', 'a.metric')
                    ->where('b.fiscal_year', $question->toYear)
                    ->whereRaw('b.definition_variant is not distinct from a.definition_variant');
            })
            ->join('municipalities as m', 'm.id', '=', 'a.municipality_id')
            ->join('finance_lines as l', 'l.code', '=', 'a.metric')
            ->where('a.fiscal_year', $question->fromYear)
            ->whereIn('a.municipality_id', $question->townIds)
            ->whereIn('a.metric', $question->lineCodes)
            ->orderBy('l.sort')->orderBy('m.name')
            ->get([
                'm.name as town', 'l.label as line', 'a.value as from_value', 'b.value as to_value',
                DB::raw('(b.value - a.value)::numeric(20,2) as change'),
                // M26 percent: over the size of the earlier value, none from a zero base.
                DB::raw('case when a.value <> 0 then round((b.value - a.value) / abs(a.value) * 100, 1) end as percent_change'),
            ])
            ->map(fn (stdClass $span): AskFigureSpan => new AskFigureSpan(
                town: $span->town,
                line: $span->line,
                fromYear: $question->fromYear,
                toYear: $question->toYear,
                fromValue: $span->from_value,
                toValue: $span->to_value,
                change: $span->change,
                percentChange: $span->percent_change === null ? null : (string) $span->percent_change,
            ))->all());
    }

    /**
     * Each named town, line and year with no published figure, so an answer says Not available instead of zero.
     *
     * @param  list<AskFigureRow>  $rows
     * @return list<string>
     */
    private function notAvailable(AskFigureQuestion $question, array $rows): array
    {
        if ($question->filter !== 'all') {
            return [];
        }

        $published = [];

        foreach ($rows as $row) {
            $published["{$row->town}|{$row->line}|{$row->fiscalYear}"] = true;
        }

        $towns = DB::table('municipalities')->whereIn('id', $question->townIds)->orderBy('name')->pluck('name')->push(self::SUM_LABEL);
        $lines = DB::table('finance_lines')->whereIn('code', $question->lineCodes)->orderBy('sort')->pluck('label');
        $missing = [];

        foreach ($towns as $town) {
            foreach ($lines as $line) {
                foreach (range($question->fromYear, $question->toYear) as $year) {
                    if (! isset($published["{$town}|{$line}|{$year}"])) {
                        $missing[] = "{$town}, {$line}, FY{$year}";
                    }
                }
            }
        }

        return $missing;
    }

    /** The stored report at the cited page, through the same public route the Economy page links (D37). */
    private function sourceUrl(?string $figureId, ?string $location): ?string
    {
        if ($figureId === null) {
            return null;
        }

        $url = route('public.finance-sources.show', $figureId, absolute: false);

        return preg_match('/^pages?\s+(\d+)/i', (string) $location, $page) === 1 ? "{$url}#page={$page[1]}" : $url;
    }
}
