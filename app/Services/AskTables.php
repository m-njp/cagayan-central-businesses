<?php

namespace App\Services;

use App\Data\AskBusinessCounts;
use App\Data\AskFigureRow;
use App\Data\AskFinanceContext;
use App\Data\AskTable;
use App\Data\AskTableCell;
use App\Data\AskTableColumn;
use App\Data\AskTableRow;

/**
 * Answer tables built from the SQL rows an answer was given, so the model never writes one: one town reads lines by
 * year, several towns or a ranking read one table per line with towns as rows, and business counts read Active, New and
 * Closed. Years run oldest to newest as columns, as on the Economy page (design.md, "Dense Data Rule").
 */
final class AskTables
{
    private const string SUM_LABEL = 'Sum of Reporting Towns';

    public function __construct(private readonly PesoFormat $pesos) {}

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

        return array_values($rows->groupBy('line')->map(function ($lineRows, string $line) use ($years, $columns, $exact, $max): AskTable {
            $byTown = $lineRows->groupBy('town');
            $latest = end($years);
            // A single year reads as a ranking, largest first; several years read alphabetically. The sum comes last.
            $amount = fn (string $town): string => $this->pesos->decimal((string) ($byTown[$town]->firstWhere('fiscalYear', $latest)->value ?? '0'));
            $order = $byTown->keys()->reject(self::SUM_LABEL)->sort(fn (string $a, string $b): int => count($years) === 1
                ? bccomp($amount($b), $amount($a), 2) ?: strcmp($a, $b)
                : strcmp($a, $b))->values();
            $tableRows = $order->take($max)->map(fn (string $town): AskTableRow => $this->row($town, $byTown[$town]->all(), $years))->all();

            if ($byTown->has(self::SUM_LABEL)) {
                $tableRows[] = $this->row(self::SUM_LABEL, $byTown[self::SUM_LABEL]->all(), $years);
            }

            return new AskTable(
                title: "{$line} by Town",
                columns: $columns,
                rows: array_values($tableRows),
                exact: $exact,
                note: $order->count() > $max ? "Showing {$max} of {$order->count()} towns." : null,
            );
        })->all());
    }

    public function business(AskBusinessCounts $counts): AskTable
    {
        return new AskTable(
            title: $counts->groupedBy === 'town' ? "Businesses by Town in {$counts->year}" : "Businesses in {$counts->scope} in {$counts->year}",
            columns: [new AskTableColumn('Active', 'count'), new AskTableColumn('New', 'count'), new AskTableColumn('Closed', 'count')],
            rows: array_map(fn ($row): AskTableRow => new AskTableRow($row->label, [
                new AskTableCell((string) $row->active),
                new AskTableCell((string) $row->new),
                new AskTableCell((string) $row->closed),
            ]), $counts->rows),
            note: 'Simulated data',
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
