<?php

namespace App\Queries;

use App\Data\AskFigureQuestion;
use App\Data\AskFigureRow;
use App\Data\AskFigureSpan;
use App\Data\AskFinanceContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The verified figures an Ask Kita answer may quote. Everything comes from stats_finance_year, which holds signed-off
 * figures only, so a pending figure can never reach an answer. Changes, ranks and spans are computed here in SQL;
 * the model only describes them (metrics.md M26, M27).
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
            rank: $row->income_rank === null ? null : (int) $row->income_rank,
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
        );
    }

    /** @return Collection<int, stdClass> */
    private function rows(AskFigureQuestion $question): Collection
    {
        // Income rank among all reporting towns, with ties sharing a place (the dashboard rank rule, M26).
        $ranked = DB::table('stats_finance_year')
            ->select('*')
            ->selectRaw('case when municipality_id is not null and metric = ? then rank() over (partition by metric, fiscal_year, municipality_id is null order by value desc) end as income_rank', [self::RANKED_LINE])
            ->selectRaw('case when municipality_id is not null and metric = ? then count(*) over (partition by metric, fiscal_year, municipality_id is null) end as ranked_of', [self::RANKED_LINE])
            ->whereIn('metric', $question->lineCodes)
            ->whereBetween('fiscal_year', [$question->fromYear, $question->toYear]);

        return DB::query()->fromSub($ranked, 'r')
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
            })
            ->orderBy('l.sort')->orderByRaw('r.municipality_id is not null')->orderBy('r.fiscal_year')
            ->orderByRaw('r.income_rank asc nulls last')->orderBy('m.name')
            ->get([
                'm.name as town', 'l.label as line', 'r.fiscal_year', 'r.value', 'r.change', 'r.percent_change',
                'r.comparable', 'r.restated_in', 'r.income_rank', 'r.ranked_of', 'r.reporting_towns', 'r.total_towns',
                'f.public_id as figure_id', 'f.location',
            ]);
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
