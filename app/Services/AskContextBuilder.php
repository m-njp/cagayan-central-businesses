<?php

namespace App\Services;

use App\Data\AskBusinessCounts;
use App\Data\AskFigureRow;
use App\Data\AskFinanceContext;
use App\Data\AskTable;
use App\Data\AskVerificationFacts;
use App\Data\AskWishes;
use Illuminate\Support\Str;

/**
 * Formats retrieved knowledge, verified SQL government finances (all 29 towns and up to 12 years in dense matrix form
 * to keep prompts around ~600-1,200 tokens without downsampling), multi-year business trends, and public Word Cloud
 * wishes into compact model context, and extracts structured numeric facts for AskNumberCheck.
 */
final class AskContextBuilder
{
    private const string SUM_LABEL = 'Sum of Reporting Towns';

    public function __construct(
        private readonly PesoFormat $pesos,
        private readonly FinanceYears $financeYears,
    ) {}

    /**
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string, topic?: string}>  $entries
     * @param  list<AskTable>  $tables
     * @param  ?int  $leaders  rankings and business lists send only this many rows, unless the visitor asked for the list
     */
    public function build(
        array $entries,
        ?AskFinanceContext $finance,
        ?AskBusinessCounts $counts,
        ?AskWishes $wishes,
        array $tables,
        bool $exact,
        ?int $leaders = null,
    ): string {
        $sections = [];

        if ($entries !== []) {
            $sections[] = "KITA KNOWLEDGE\n".implode("\n", array_map(fn (array $entry): string => "[{$entry['title']}] {$entry['text']}", $entries));
        }

        if ($finance !== null) {
            $sections[] = $this->formatFinance($finance, $exact, $leaders);
            $years = $this->yearsNote($finance);

            if ($years !== null) {
                $sections[] = $years;
            }

            if ($finance->notAvailable !== []) {
                $sections[] = 'NOT AVAILABLE: '.Str::limit(implode('; ', $finance->notAvailable), 350);
            }
        }

        if ($counts !== null) {
            $sections[] = $this->formatBusiness($counts, $leaders);
        }

        if ($wishes !== null) {
            $items = array_map(fn ($item): string => "{$item->label}:{$item->count}".($item->active === null ? '' : " ({$item->active} active)"), $wishes->items);
            $active = array_filter($wishes->items, fn ($item): bool => $item->active !== null) === []
                ? ''
                : '; "N active" is how many businesses of that type are active in the town now, simulated data';
            $sections[] = "PUBLIC WISH WORD CLOUD ({$wishes->town}, {$wishes->sourceLabel}, as of {$wishes->asOf}, total {$wishes->totalWishes}; voluntary resident interest, NOT investment advice{$active})\n".implode(', ', $items);
        }

        if ($tables !== []) {
            $towns = $finance === null ? 0 : count(array_unique(array_map(
                fn (AskFigureRow $row): string => $row->town,
                array_filter($finance->rows, fn (AskFigureRow $row): bool => $row->reportingTowns === null),
            )));
            $note = 'TABLE shown below: '.implode('; ', array_map(fn (AskTable $table): string => $table->title, $tables)).'.';

            if ($finance !== null && $finance->question->ranking && $towns > 5) {
                $note .= " The table lists all {$towns} towns; name only the few that answer the question.";
            }

            $sections[] = $note;
        }

        return implode("\n\n", $sections);
    }

    /**
     * Structured numeric operands and true ordered series for AskNumberCheck, eliminating contiguous-slice failures
     * caused by interleaved YoY changes and rank metadata.
     */
    public function facts(?AskFinanceContext $finance, ?AskBusinessCounts $counts, ?AskWishes $wishes): AskVerificationFacts
    {
        $series = [];
        $amounts = [];
        $percents = [];
        $validCounts = [];

        if ($finance !== null) {
            $grouped = [];

            foreach ($finance->rows as $row) {
                $val = (float) $row->value;
                $amounts[] = $val;
                $grouped["{$row->town}|{$row->line}"][$row->fiscalYear] = $val;

                if ($row->change !== null && $row->comparable) {
                    $amounts[] = (float) $row->change;
                }

                if ($row->percentChange !== null && $row->comparable) {
                    $percents[] = (float) $row->percentChange;
                }

                foreach ([$row->rank, $row->rankedOf, $row->reportingTowns, $row->totalTowns] as $meta) {
                    if ($meta !== null) {
                        $validCounts[] = $meta;
                    }
                }
            }

            foreach ($grouped as $byYear) {
                ksort($byYear);
                $values = array_values($byYear);

                if (count($values) >= 2) {
                    $series[] = $values;
                }
            }

            foreach ($finance->spans as $span) {
                $amounts[] = (float) $span->fromValue;
                $amounts[] = (float) $span->toValue;
                $amounts[] = (float) $span->change;

                if ($span->percentChange !== null) {
                    $percents[] = (float) $span->percentChange;
                }
            }

            foreach ($finance->summaries as $summary) {
                $validCounts[] = $summary->reportingCount;
                $validCounts[] = $summary->positiveCount;
                $validCounts[] = $summary->negativeCount;
                $validCounts[] = $summary->increasedCount;
                $validCounts[] = $summary->decreasedCount;

                if ($summary->average !== null) {
                    $amounts[] = (float) $summary->average;
                }

                if ($summary->median !== null) {
                    $amounts[] = (float) $summary->median;
                }
            }

            $townRowCount = count(array_filter($finance->rows, fn (AskFigureRow $row): bool => $row->reportingTowns === null));

            if ($townRowCount > 0) {
                $validCounts[] = $townRowCount;
            }
        }

        if ($counts !== null) {
            $validCounts[] = count($counts->rows);

            foreach ($counts->rows as $row) {
                $amounts[] = (float) $row->active;
                $amounts[] = (float) $row->new;
                $amounts[] = (float) $row->closed;
                $validCounts[] = $row->active;
                $validCounts[] = $row->new;
                $validCounts[] = $row->closed;
            }

            $amounts[] = (float) array_sum(array_column($counts->rows, 'active'));
            $amounts[] = (float) array_sum(array_column($counts->rows, 'new'));
            $amounts[] = (float) array_sum(array_column($counts->rows, 'closed'));

            foreach ($counts->series as $item) {
                $activeSeries = [];

                foreach ($item->points as $point) {
                    $activeSeries[] = (float) $point->active;
                    $amounts[] = (float) $point->active;
                    $amounts[] = (float) $point->new;
                    $amounts[] = (float) $point->closed;

                    if ($point->activeChange !== null) {
                        $amounts[] = (float) $point->activeChange;
                    }

                    if ($point->activePercent !== null) {
                        $percents[] = (float) $point->activePercent;
                    }
                }

                if (count($activeSeries) >= 2) {
                    $series[] = $activeSeries;
                }
            }
        }

        if ($wishes !== null) {
            $validCounts[] = count($wishes->items);
            $validCounts[] = $wishes->totalWishes;
            $amounts[] = (float) $wishes->totalWishes;

            foreach ($wishes->items as $item) {
                $validCounts[] = $item->count;
                $amounts[] = (float) $item->count;

                if ($item->active !== null) {
                    $validCounts[] = $item->active;
                }
            }
        }

        return new AskVerificationFacts(
            series: $series,
            amounts: $amounts,
            percents: $percents,
            validCounts: array_values(array_unique($validCounts)),
        );
    }

    /**
     * Dense matrix encoding of verified COA rows: keeps all 29 towns and all 12 years in ~200-350 tokens instead of
     * verbose per-cell pipe tables (~1,400 tokens). Preserves province comparison for any town decline year.
     */
    /**
     * A question with no year loads only the latest year, so the model is told the other years exist; without this it
     * read "CONTEXT holds FY2025" as "Kita has only FY2025" and wrote MISSING (owner report, 26-12-09).
     */
    private function yearsNote(AskFinanceContext $finance): ?string
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();
        $from = $finance->question->fromYear;
        $to = $finance->question->toYear;

        if ($from <= $first && $to >= $last) {
            return null;
        }

        $held = $from === $to ? "FY{$from}" : "FY{$from} to FY{$to}";

        return "YEARS: CONTEXT holds {$held}. Kita has verified figures from FY{$first} to FY{$last}.";
    }

    private function formatFinance(AskFinanceContext $finance, bool $exact, ?int $leaders): string
    {
        $lines = ['VERIFIED COA GOVERNMENT FIGURES'];

        foreach ($finance->spans as $span) {
            $lines[] = sprintf(
                'Span %s %s (FY%d to FY%d): %s to %s (%s)',
                $span->town,
                $span->line,
                $span->fromYear,
                $span->toYear,
                $this->compactPeso($span->fromValue, $exact),
                $this->compactPeso($span->toValue, $exact),
                $this->compactDelta($span->change, $span->percentChange, $exact),
            );
        }

        foreach ($finance->summaries as $s) {
            $lines[] = sprintf(
                'Stats %s FY%d (%d reporting): avg %s, med %s, %d positive, %d deficit, %d up, %d down',
                $s->line,
                $s->fiscalYear,
                $s->reportingCount,
                $s->average === null ? 'N/A' : $this->compactPeso($s->average, $exact),
                $s->median === null ? 'N/A' : $this->compactPeso($s->median, $exact),
                $s->positiveCount,
                $s->negativeCount,
                $s->increasedCount,
                $s->decreasedCount,
            );
        }

        if ($finance->rows === []) {
            $lines[] = 'None published for these years.';

            return implode("\n", $lines);
        }

        // Ranking / single-year province view: ultra-compact ordered town list (all 29 towns in ~240 tokens).
        if ($finance->question->ranking) {
            foreach (collect($finance->rows)->groupBy(fn (AskFigureRow $r): string => "{$r->line}|{$r->fiscalYear}") as $group) {
                $first = $group->first();

                if ($first === null) {
                    continue;
                }

                $sum = $group->first(fn (AskFigureRow $r): bool => $r->reportingTowns !== null);
                $towns = $group->filter(fn (AskFigureRow $r): bool => $r->reportingTowns === null)->values();
                $header = "FY{$first->fiscalYear} {$first->line}";

                if ($leaders !== null && $towns->count() > $leaders) {
                    $header .= " (first {$leaders} of {$towns->count()} in the order asked)";
                    $towns = $towns->take($leaders);
                }

                if ($sum !== null) {
                    $header .= " (Sum of Reporting Towns: {$this->compactPeso($sum->value, $exact)}, {$sum->reportingTowns}/{$sum->totalTowns}";

                    if ($sum->change !== null && $sum->comparable) {
                        $header .= ', '.$this->compactDelta($sum->change, $sum->percentChange, $exact);
                    }

                    $header .= ')';
                }

                $items = [];

                foreach ($towns as $idx => $row) {
                    $entry = ($idx + 1).".{$row->town}:{$this->compactPeso($row->value, $exact)}";

                    if ($row->percentChange !== null && $row->comparable) {
                        $sign = str_starts_with($row->percentChange, '-') ? '' : '+';
                        $entry .= "({$sign}{$row->percentChange}%)";
                    }

                    $items[] = $entry;
                }

                $lines[] = $header.': '.implode(' | ', $items);
            }

            return implode("\n", $lines);
        }

        // Single or multi-town time series: one compact line per (town, line). Include Sum of Reporting Towns only
        // when province itself was requested, or for the latest year and any decline year (for M26 province context).
        $townRows = array_values(array_filter($finance->rows, fn (AskFigureRow $r): bool => $r->reportingTowns === null));
        $sumRows = array_values(array_filter($finance->rows, fn (AskFigureRow $r): bool => $r->reportingTowns !== null));

        $declineKeys = [];

        foreach ($townRows as $row) {
            if ($row->change !== null && $row->comparable && bccomp($this->pesos->decimal($row->change), '0', 2) < 0) {
                $declineKeys["{$row->line}|{$row->fiscalYear}"] = true;
            }
        }

        foreach (collect($townRows)->groupBy(fn (AskFigureRow $r): string => "{$r->town}|{$r->line}") as $group) {
            $first = $group->first();

            if ($first === null) {
                continue;
            }

            $cells = [];

            foreach ($group->sortBy('fiscalYear') as $row) {
                $meta = [];

                if ($row->change !== null && $row->comparable) {
                    $meta[] = $this->compactDelta($row->change, $row->percentChange, $exact);
                } elseif ($row->change !== null) {
                    $meta[] = 'nc';
                }

                if ($row->rank !== null && $row->fiscalYear === $finance->question->toYear) {
                    $meta[] = "rank {$row->rank}/{$row->rankedOf}";
                }

                if ($row->restatedIn !== null) {
                    $meta[] = "restated FY{$row->restatedIn}";
                }

                $cells[] = "{$row->fiscalYear}:{$this->compactPeso($row->value, $exact)}".($meta === [] ? '' : '('.implode(', ', $meta).')');
            }

            $lines[] = "{$first->town} | {$first->line}: ".implode('; ', $cells);
        }

        if ($sumRows !== []) {
            $provinceOnly = $townRows === [];

            foreach (collect($sumRows)->groupBy('line') as $line => $group) {
                $sorted = $group->sortBy('fiscalYear')->values();
                $kept = $provinceOnly
                    ? $sorted
                    : $sorted->filter(fn (AskFigureRow $r): bool => $r->fiscalYear === $finance->question->toYear || isset($declineKeys["{$r->line}|{$r->fiscalYear}"]));

                if ($kept->isEmpty()) {
                    continue;
                }

                $cells = $kept->map(function (AskFigureRow $row) use ($exact): string {
                    $meta = ["{$row->reportingTowns}/{$row->totalTowns}"];

                    if ($row->change !== null && $row->comparable) {
                        $meta[] = $this->compactDelta($row->change, $row->percentChange, $exact);
                    }

                    return "{$row->fiscalYear}:{$this->compactPeso($row->value, $exact)}(".implode(', ', $meta).')';
                })->all();

                $lines[] = self::SUM_LABEL." | {$line}: ".implode('; ', $cells);
            }
        }

        return implode("\n", $lines);
    }

    private function formatBusiness(AskBusinessCounts $counts, ?int $leaders): string
    {
        $label = $counts->simulated ? 'simulated data' : 'approved records';

        if ($counts->series !== []) {
            $series = $leaders === null ? $counts->series : array_slice($counts->series, 0, $leaders);
            $more = count($counts->series) > count($series) ? ', first '.count($series).' of '.count($counts->series) : '';
            $lines = ["BUSINESS TRENDS ({$counts->scope}, by {$counts->groupedBy}, {$label}; years ".implode(',', $counts->years)."; counts only, never sales{$more})"];

            foreach ($series as $item) {
                $byYear = collect($item->points)->keyBy('year');
                $vals = array_map(function (int $y) use ($byYear): string {
                    $point = $byYear->get($y);

                    return $point === null ? 'N/A' : (string) $point->active;
                }, $counts->years);
                $first = $item->points[0];
                $last = $item->points[count($item->points) - 1];
                $delta = $last->active - $first->active;
                $sign = $delta > 0 ? '+' : '';
                $lines[] = "{$item->label}: ".implode(',', $vals)." ({$sign}{$delta}; {$last->year} new {$last->new}, closed {$last->closed})";
            }

            return implode("\n", $lines);
        }

        $rows = $leaders === null ? $counts->rows : array_slice($counts->rows, 0, $leaders);
        $more = count($counts->rows) > count($rows) ? ', first '.count($rows).' of '.count($counts->rows) : '';
        $lines = ["BUSINESS COUNTS ({$counts->scope}, {$counts->year}, by {$counts->groupedBy}, {$label}; Active/New/Closed, never sales{$more})"];

        foreach ($rows as $row) {
            $lines[] = "{$row->label}: {$row->active}/{$row->new}/{$row->closed}";
        }

        $lines[] = 'Total: '.array_sum(array_column($counts->rows, 'active')).'/'.array_sum(array_column($counts->rows, 'new')).'/'.array_sum(array_column($counts->rows, 'closed'));

        return implode("\n", $lines);
    }

    private function compactPeso(string $value, bool $exact): string
    {
        if ($exact) {
            return $this->pesos->accounting($value, true);
        }

        $negative = str_starts_with($value, '-');
        $size = $this->pesos->decimal(ltrim($value, '-'));

        $short = match (true) {
            bccomp($size, '1000000000', 2) >= 0 => '₱'.$this->trim(bcadd(bcdiv($size, '1000000000', 3), '0.005', 2)).'B',
            bccomp($size, '1000000', 2) >= 0 => '₱'.$this->trim(bcadd(bcdiv($size, '1000000', 3), '0.005', 2)).'M',
            default => $this->pesos->exact(ltrim($value, '-')),
        };

        return $negative ? "({$short})" : $short;
    }

    private function compactDelta(string $change, ?string $percent, bool $exact): string
    {
        $cmp = bccomp($this->pesos->decimal($change), '0', 2);

        if ($cmp === 0) {
            return '0';
        }

        $sign = $cmp > 0 ? '+' : '-';
        $amount = $this->compactPeso(ltrim($change, '-'), $exact);

        return "{$sign}{$amount}".($percent === null ? '' : ' '.($cmp > 0 ? '+' : '-').ltrim($percent, '-').'%');
    }

    private function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
