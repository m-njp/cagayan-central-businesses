<?php

namespace App\Queries;

use App\Data\AskBusinessCounts;
use App\Data\AskBusinessQuestion;
use App\Data\AskBusinessRow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Active, new and closed businesses for an Ask Kita answer (metrics.md M28), summed in SQL from stats_area_year, which
 * holds approved records only (P15). Counts only, never sales, so the privacy guard's sales rules do not apply. Business
 * records are simulated until a real registry is loaded, so counts exist only while the Simulated data label can show
 * (P13, D37), the rule BusinessCategoriesQuery follows.
 */
final class AskBusinessCountsQuery
{
    public function get(AskBusinessQuestion $question): ?AskBusinessCounts
    {
        $latest = DB::table('stats_area_year')->max('year');

        if (! config('cagayan.simulated') || $latest === null) {
            return null;
        }

        $year = min((int) $latest, $question->year ?? (int) $latest);
        $byTown = $question->ranking || count($question->townIds) > 1;
        $label = $byTown ? 'm.name' : 'c.name';

        $rows = DB::table('stats_area_year as s')
            ->join('barangays as b', 'b.id', '=', 's.barangay_id')
            ->join('municipalities as m', 'm.id', '=', 'b.municipality_id')
            ->join('business_types as t', 't.id', '=', 's.business_type_id')
            ->join('business_categories as c', 'c.id', '=', 't.business_category_id')
            ->where('s.year', $year)
            ->when($question->townIds !== [], fn (Builder $query) => $query->whereIn('m.id', $question->townIds))
            ->when($question->categoryIds !== [], fn (Builder $query) => $query->whereIn('c.id', $question->categoryIds))
            ->groupBy(DB::raw($label))
            ->orderByRaw($byTown ? 'sum(s.active_count) desc, m.name' : 'min(c.sort_order), c.name')
            ->selectRaw("{$label} as label, sum(s.active_count) as active, sum(s.new_count) as new, sum(s.closed_count) as closed")
            ->limit((int) config('cagayan.ask.table_rows_max'))
            ->get();

        $towns = DB::table('municipalities')->whereIn('id', $question->townIds)->orderBy('name')->pluck('name');

        return new AskBusinessCounts(
            scope: $towns->isEmpty() ? 'Cagayan' : $towns->implode(' and '),
            groupedBy: $byTown ? 'town' : 'Business Category',
            year: $year,
            rows: array_values($rows->map(fn (stdClass $row): AskBusinessRow => new AskBusinessRow(
                label: (string) $row->label,
                active: (int) $row->active,
                new: (int) $row->new,
                closed: (int) $row->closed,
            ))->all()),
        );
    }
}
