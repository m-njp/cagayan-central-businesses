<?php

namespace App\Services;

use App\Data\AskBusinessCounts;
use App\Data\AskFigureRow;
use App\Data\AskFinanceContext;
use App\Data\AskTable;
use App\Data\AskTableCell;
use App\Data\AskTableColumn;
use App\Data\AskTableRow;
use App\Data\AskWishes;

/**
 * Answer tables built from SQL rows and never written by the model: single-town finances read lines by year,
 * multi-town/ranking finances read towns by year (preserving SQL sort order and setting ranked = true), business
 * counts read Active/New/Closed or multi-year trends by year, and public wishes read top Word Cloud tallies.
 */
final class AskTables
{
    private const string SUM_LABEL = 'Sum of Reporting Towns';

    /** @return list<AskTable> */
    public function finance(AskFinanceContext $figures, bool $exact): array
    {
        if ($figures->rows === []) {
            return [];
        }

        $rows = collect($figures->rows);
        $towns = $rows->pluck('town')->reject(self::SUM_LABEL)->unique();
        $years = array_values(array_map(intval(...), $rows->pluck('fiscalYear')->unique()->sort()->all()));
        $columns = array_map(fn (int $year): AskTableColumn => new AskTableColumn("FY{$year}", 'peso'), $years);

        if ($towns->count() <= 1 && ! $figures->question->ranking) {
            $town = $towns->first() ?? self::SUM_LABEL;

            return [new AskTable(
                title: "{$town} Government Finances",
                columns: $columns,
                rows: array_values($rows->where('town', $town)->groupBy('line')->map(fn ($lineRows, string $line): AskTableRow => $this->row($line, $lineRows->all(), $years))->all()),
                exact: $exact,
            )];
        }

        $max = (int) config('cagayan.ask.table_rows_max');
        $isRanked = $figures->question->ranking && count($years) === 1;

        return array_values($rows->groupBy('line')->map(function ($lineRows, string $line) use ($years, $columns, $exact, $max, $isRanked, $figures): AskTable {
            $byTown = $lineRows->groupBy('town');
            // Preserve the exact SQL sort order (supports ascending bottom-N, growth-rate and deficit queries).
            $order = $byTown->keys()->reject(self::SUM_LABEL)->values();

            if (! $figures->question->ranking && count($years) > 1) {
                $order = $order->sort()->values();
            }

            $tableRows = $order->take($max)->map(fn (string $town): AskTableRow => $this->row($town, $byTown[$town]->all(), $years))->all();

            if ($byTown->has(self::SUM_LABEL)) {
                $tableRows[] = $this->row(self::SUM_LABEL, $byTown[self::SUM_LABEL]->all(), $years);
            }

            $title = match (true) {
                $figures->question->filter === 'deficit' => "{$line} Deficits by Town",
                $figures->question->sortBy === 'percent_change' => "{$line} Growth by Town",
                $figures->question->sortDirection === 'asc' && $isRanked => "Lowest {$line} by Town",
                default => "{$line} by Town",
            };

            return new AskTable(
                title: $title,
                columns: $columns,
                rows: array_values($tableRows),
                exact: $exact,
                note: $order->count() > $max ? "Showing {$max} of {$order->count()} towns." : null,
                ranked: $isRanked,
            );
        })->all());
    }

    public function business(AskBusinessCounts $counts): AskTable
    {
        $note = $counts->simulated ? 'Simulated data' : 'Registered businesses only';

        if ($counts->series !== [] && count($counts->years) > 1) {
            $columns = array_map(fn (int $year): AskTableColumn => new AskTableColumn((string) $year, 'count'), $counts->years);
            $rows = [];

            foreach ($counts->series as $item) {
                $byYear = collect($item->points)->keyBy('year');
                $cells = array_map(function (int $year) use ($byYear): ?AskTableCell {
                    $point = $byYear->get($year);

                    return $point === null
                        ? null
                        : new AskTableCell(
                            (string) $point->active,
                            $point->activeChange === null ? null : (string) $point->activeChange,
                            $point->activePercent,
                        );
                }, $counts->years);
                $rows[] = new AskTableRow($item->label, $cells);
            }

            return new AskTable(
                title: "Active Businesses by {$counts->groupedBy} in {$counts->scope}",
                columns: $columns,
                rows: $rows,
                note: $note,
            );
        }

        return new AskTable(
            title: $counts->groupedBy === 'town'
                ? "Businesses by Town in {$counts->year}"
                : "Businesses by {$counts->groupedBy} in {$counts->scope} ({$counts->year})",
            columns: [
                new AskTableColumn('Active', 'count'),
                new AskTableColumn('New', 'count'),
                new AskTableColumn('Closed', 'count'),
            ],
            rows: array_map(fn ($row): AskTableRow => new AskTableRow($row->label, [
                new AskTableCell((string) $row->active),
                new AskTableCell((string) $row->new),
                new AskTableCell((string) $row->closed),
            ]), $counts->rows),
            note: $note,
            ranked: $counts->groupedBy === 'town',
        );
    }

    public function wishes(AskWishes $wishes): AskTable
    {
        return new AskTable(
            title: "Most Wished Businesses in {$wishes->town}",
            columns: [new AskTableColumn('Wishes', 'count')],
            rows: array_map(fn ($item): AskTableRow => new AskTableRow(
                $item->label,
                [new AskTableCell((string) $item->count)],
            ), array_slice($wishes->items, 0, 10)),
            note: "{$wishes->sourceLabel} (as of {$wishes->asOf})",
            ranked: true,
        );
    }

    /**
     * @param  array<int, AskFigureRow>  $rows
     * @param  list<int>  $years
     */
    private function row(string $label, array $rows, array $years): AskTableRow
    {
        $byYear = collect($rows)->keyBy('fiscalYear');

        return new AskTableRow($label, array_map(function (int $year) use ($byYear): ?AskTableCell {
            $row = $byYear->get($year);

            return $row === null ? null : new AskTableCell($row->value, $row->comparable ? $row->change : null, $row->comparable ? $row->percentChange : null);
        }, $years));
    }
}
