<?php

namespace App\Queries;

use App\Data\AskBusinessCounts;
use App\Data\AskBusinessQuestion;
use App\Data\AskBusinessRow;
use App\Data\AskBusinessTrendPoint;
use App\Data\AskBusinessTrendSeries;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Active, new and closed business counts and multi-year trends for Ask Kita (metrics.md M28), summed in SQL from
 * stats_area_year (approved records only, P15). Counts only, never sales. Supports grouping by Business Category,
 * PSIC Industry, Business Type, Barangay or town, and multi-year trends matching BusinessTrendsQuery.
 */
final class AskBusinessCountsQuery
{
    private const array GROUP_LABELS = [
        'town' => 'town',
        'industry' => 'PSIC Industry',
        'type' => 'Business Type',
        'barangay' => 'Barangay',
        'category' => 'Business Category',
    ];

    public function get(AskBusinessQuestion $question): ?AskBusinessCounts
    {
        $bounds = DB::table('stats_area_year')->selectRaw('min(year) as first_year, max(year) as last_year')->first();

        if (! config('cagayan.simulated') || $bounds?->last_year === null) {
            return null;
        }

        $firstAvailable = (int) $bounds->first_year;
        $latest = (int) $bounds->last_year;
        $year = max($firstAvailable, min($latest, $question->year ?? $latest));
        $groupBy = $this->resolveGroupBy($question);
        $towns = DB::table('municipalities')->whereIn('id', $question->townIds)->orderBy('name')->pluck('name');
        $scope = $towns->isEmpty() ? 'Cagayan' : $towns->implode(' and ');

        if ($question->trends) {
            return $this->trends($question, $groupBy, $scope, $firstAvailable, $latest);
        }

        $labelColumn = $this->labelColumn($groupBy);
        $order = match ($question->sortBy) {
            'new' => 'sum(s.new_count) desc, label',
            'closed' => 'sum(s.closed_count) desc, label',
            default => $groupBy === 'category' && ! $question->ranking
                ? 'min(c.sort_order), c.name'
                : 'sum(s.active_count) desc, label',
        };

        $rows = $this->baseQuery($question)
            ->where('s.year', $year)
            ->groupBy(DB::raw($labelColumn))
            ->orderByRaw($order)
            ->selectRaw("{$labelColumn} as label, sum(s.active_count) as active, sum(s.new_count) as new, sum(s.closed_count) as closed")
            ->limit((int) config('cagayan.ask.table_rows_max'))
            ->get();

        return new AskBusinessCounts(
            scope: $scope,
            groupedBy: self::GROUP_LABELS[$groupBy],
            year: $year,
            rows: array_values($rows->map(fn (stdClass $row): AskBusinessRow => new AskBusinessRow(
                label: (string) $row->label,
                active: (int) $row->active,
                new: (int) $row->new,
                closed: (int) $row->closed,
            ))->all()),
            simulated: (bool) config('cagayan.simulated'),
        );
    }

    private function trends(
        AskBusinessQuestion $question,
        string $groupBy,
        string $scope,
        int $firstAvailable,
        int $latest,
    ): AskBusinessCounts {
        $from = max($firstAvailable, $question->fromYear ?? $firstAvailable);
        $to = min($latest, $question->toYear ?? $latest);

        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $labelColumn = $this->labelColumn($groupBy);
        $grouped = $this->baseQuery($question)
            ->whereBetween('s.year', [$from, $to])
            ->groupBy(DB::raw($labelColumn), 's.year')
            ->selectRaw("{$labelColumn} as label, s.year, sum(s.active_count) as active, sum(s.new_count) as new, sum(s.closed_count) as closed");

        $cells = DB::query()->fromSub($grouped, 'g')
            ->selectRaw(<<<'SQL'
                g.label,
                g.year,
                g.active,
                g.new,
                g.closed,
                lag(g.year) over (partition by g.label order by g.year) as prior_year,
                g.active - lag(g.active) over (partition by g.label order by g.year) as active_change,
                round((g.active - lag(g.active) over (partition by g.label order by g.year)) * 100.0 / nullif(lag(g.active) over (partition by g.label order by g.year), 0), 1) as active_percent
                SQL)
            ->orderBy('g.label')->orderBy('g.year')
            ->get();

        $years = array_values(array_map('intval', $cells->pluck('year')->unique()->sort()->all()));
        $latestYear = $years === [] ? $to : (int) end($years);

        $built = [];

        foreach ($cells->groupBy('label') as $label => $group) {
            $points = array_values($group->map(function (stdClass $cell): AskBusinessTrendPoint {
                $comparable = $cell->prior_year !== null && (int) $cell->prior_year === (int) $cell->year - 1;

                return new AskBusinessTrendPoint(
                    year: (int) $cell->year,
                    active: (int) $cell->active,
                    new: (int) $cell->new,
                    closed: (int) $cell->closed,
                    activeChange: $comparable && $cell->active_change !== null ? (int) $cell->active_change : null,
                    activePercent: $comparable && $cell->active_percent !== null ? (string) $cell->active_percent : null,
                );
            })->all());

            if ($points !== []) {
                $built[] = new AskBusinessTrendSeries((string) $label, $points);
            }
        }

        usort($built, function (AskBusinessTrendSeries $a, AskBusinessTrendSeries $b) use ($question): int {
            $aLast = $a->points[count($a->points) - 1];
            $bLast = $b->points[count($b->points) - 1];

            return match ($question->sortBy) {
                'growth' => (($bLast->active - $b->points[0]->active) <=> ($aLast->active - $a->points[0]->active)) ?: ($bLast->active <=> $aLast->active),
                'new' => $bLast->new <=> $aLast->new,
                'closed' => $bLast->closed <=> $aLast->closed,
                default => ($bLast->active <=> $aLast->active) ?: strcmp($a->label, $b->label),
            };
        });

        $series = array_slice($built, 0, (int) config('cagayan.ask.table_rows_max'));

        $rows = array_map(function (AskBusinessTrendSeries $item) use ($latestYear): AskBusinessRow {
            $last = collect($item->points)->firstWhere('year', $latestYear) ?? $item->points[count($item->points) - 1];

            return new AskBusinessRow($item->label, $last->active, $last->new, $last->closed);
        }, $series);

        return new AskBusinessCounts(
            scope: $scope,
            groupedBy: self::GROUP_LABELS[$groupBy],
            year: $latestYear,
            rows: $rows,
            series: $series,
            years: $years,
            simulated: (bool) config('cagayan.simulated'),
        );
    }

    /** @return literal-string */
    private function labelColumn(string $groupBy): string
    {
        return match ($groupBy) {
            'town' => 'm.name',
            'industry' => 't.psic_section_name',
            'type' => 't.name',
            'barangay' => 'b.name',
            default => 'c.name',
        };
    }

    private function baseQuery(AskBusinessQuestion $question): Builder
    {
        return DB::table('stats_area_year as s')
            ->join('barangays as b', 'b.id', '=', 's.barangay_id')
            ->join('municipalities as m', 'm.id', '=', 'b.municipality_id')
            ->join('business_types as t', 't.id', '=', 's.business_type_id')
            ->join('business_categories as c', 'c.id', '=', 't.business_category_id')
            ->when($question->townIds !== [], fn (Builder $query) => $query->whereIn('m.id', $question->townIds))
            ->when($question->categoryIds !== [], fn (Builder $query) => $query->whereIn('c.id', $question->categoryIds))
            ->when(filled($question->industry), function (Builder $query) use ($question): void {
                $needle = mb_strtolower(trim((string) $question->industry));
                $query->where(fn (Builder $inner) => $inner
                    ->whereRaw('lower(t.psic_section) = ?', [$needle])
                    ->orWhereRaw('lower(t.psic_section_name) like ?', ["%{$needle}%"]));
            });
    }

    private function resolveGroupBy(AskBusinessQuestion $question): string
    {
        if (array_key_exists($question->groupBy, self::GROUP_LABELS) && $question->groupBy !== 'category') {
            return $question->groupBy;
        }

        if (($question->ranking || count($question->townIds) > 1) && $question->categoryIds === [] && $question->industry === null) {
            return 'town';
        }

        return 'category';
    }
}
