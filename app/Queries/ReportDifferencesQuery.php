<?php

namespace App\Queries;

use App\Data\ReportDifferenceCell;
use App\Data\ReportDifferenceDetail;
use App\Data\ReportDifferenceItem;
use App\Data\ReportDifferencePrintoutTown;
use App\Data\ReportDifferenceRow;
use App\Data\ReportDifferences;
use App\Data\ReportDifferencesPrintout;
use App\Enums\FinanceAvailability;
use App\Enums\FinanceDocumentKind;
use App\Enums\FinanceFigureStatus;
use App\Models\FinanceDocument;
use App\Models\FinanceLine;
use App\Models\Municipality;
use App\Services\FinanceReportIssues;
use App\Services\PublicExecutiveSummaries;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Findings by municipality and report year from the Executive Summary (data/towns/finances/issues, D49). Errors and
 * warnings count; of the informational notes only "between reports" ones do, such as a later report restating a year.
 */
final class ReportDifferencesQuery
{
    public const array FAMILIES = ['report', 'between_reports', 'reading'];

    public function __construct(
        private FinanceReportIssues $issues,
        private PublicExecutiveSummaries $summaries,
    ) {}

    public function get(): ReportDifferences
    {
        $documents = $this->documents()->get(['municipality_id', 'fiscal_year']);
        $years = array_values(array_unique(array_map(fn (FinanceDocument $document): int => $document->fiscal_year, $documents->all())));
        sort($years);
        $statuses = $this->statusCounts();
        $findings = [];
        foreach ($years as $year) {
            foreach ($this->findings($year) as $row) {
                $findings[$row['psgc_code']][$year][$this->family($row)] ??= 0;
                $findings[$row['psgc_code']][$year][$this->family($row)]++;
            }
        }
        $held = $documents->mapWithKeys(fn (FinanceDocument $document) => [$document->municipality_id.'|'.$document->fiscal_year => true]);

        $rows = Municipality::query()->orderBy('name')->get(['id', 'psgc_code', 'name'])
            ->map(function (Municipality $town) use ($years, $held, $findings, $statuses): ReportDifferenceRow {
                $cells = [];
                foreach ($years as $year) {
                    $counts = $findings[$town->psgc_code][$year] ?? [];
                    $status = $statuses[$town->id.'|'.$year] ?? [];
                    $cells[$year] = isset($held[$town->id.'|'.$year]) ? new ReportDifferenceCell(
                        $counts['report'] ?? 0, $counts['between_reports'] ?? 0, $counts['reading'] ?? 0,
                        $status[FinanceFigureStatus::Pending->value] ?? 0,
                        ($status[FinanceFigureStatus::Verified->value] ?? 0) + ($status[FinanceFigureStatus::Superseded->value] ?? 0),
                    ) : null;
                }

                return new ReportDifferenceRow($town->psgc_code, $town->name, $cells);
            });

        return new ReportDifferences($years, array_values($rows->all()));
    }

    public function detail(Municipality $town, int $year): ?ReportDifferenceDetail
    {
        $documents = $this->documents()->where('municipality_id', $town->id)->where('fiscal_year', $year)->get();
        if ($documents->isEmpty()) {
            return null;
        }
        $sources = $this->sources($documents);
        $status = $this->statusCounts($town->id, $year)[$town->id.'|'.$year] ?? [];
        $rows = array_filter($this->findings($year), fn (array $row): bool => $row['psgc_code'] === $town->psgc_code);

        return new ReportDifferenceDetail(
            townCode: $town->psgc_code,
            town: $town->name,
            year: $year,
            sourceUrl: $sources[FinanceDocumentKind::ExecutiveSummary->value]['url'] ?? null,
            sources: array_values(array_filter($sources, fn (array $source) => $source['url'] !== null)),
            pending: $status[FinanceFigureStatus::Pending->value] ?? 0,
            verified: ($status[FinanceFigureStatus::Verified->value] ?? 0) + ($status[FinanceFigureStatus::Superseded->value] ?? 0),
            corroborated: $status['corroborated'] ?? 0,
            items: $this->items($rows, $sources, FinanceLine::query()->pluck('label', 'code')->all()),
        );
    }

    /**
     * Every municipality with a report for the year, or the one given, with its findings in the chosen families.
     *
     * @param  list<string>  $families
     */
    public function printout(int $year, ?Municipality $town, array $families): ReportDifferencesPrintout
    {
        $documents = $this->documents()->where('fiscal_year', $year)
            ->when($town, fn (Builder $query) => $query->where('municipality_id', $town?->id))
            ->with('municipality:id,psgc_code,name')->get();
        $labels = FinanceLine::query()->pluck('label', 'code')->all();
        $rows = [];
        foreach ($this->findings($year) as $row) {
            if (in_array($this->family($row), $families, true)) {
                $rows[$row['psgc_code']][] = $row;
            }
        }
        $towns = array_values($documents->groupBy('municipality_id')
            ->map(fn (Collection $held): ReportDifferencePrintoutTown => new ReportDifferencePrintoutTown(
                townCode: $held->first()->municipality->psgc_code,
                town: $held->first()->municipality->name,
                items: $this->items($rows[$held->first()->municipality->psgc_code] ?? [], $this->sources($held), $labels),
            ))
            ->sortBy('town')->all());

        return new ReportDifferencesPrintout($year, $families, $towns);
    }

    /**
     * Each document of one report that can be opened, keyed by its kind.
     *
     * @param  Collection<int, FinanceDocument>  $documents
     * @return array<string, array{label: string, url: ?string}>
     */
    private function sources(Collection $documents): array
    {
        $sources = [];
        foreach ($documents->sortBy(fn (FinanceDocument $document) => array_search($document->kind, FinanceDocumentKind::cases(), true)) as $document) {
            $key = hash('sha256', (string) $document->file);
            $url = match ($document->kind) {
                FinanceDocumentKind::ExecutiveSummary => ($this->summaries->files()[$key]['sha256'] ?? null) === $document->sha256
                    ? route('public.source-reports.show', $key, absolute: false) : null,
                default => null,
            };
            $sources[$document->kind->value] = ['label' => $document->kind->label(), 'url' => $url];
        }

        return $sources;
    }

    /**
     * One report's findings, by family and then errors first, each linked to its page in the stored PDF.
     *
     * @param  array<int, array<string, string>>  $rows
     * @param  array<string, array{label: string, url: ?string}>  $sources
     * @param  array<string, string>  $labels
     * @return list<ReportDifferenceItem>
     */
    private function items(array $rows, array $sources, array $labels): array
    {
        $items = [];
        foreach ($rows as $row) {
            $page = preg_match('/^page ([1-9][0-9]*)$/', $row['location'], $match) ? $match[1] : null;
            $kind = ($row['document_kind'] ?? '') !== '' ? $row['document_kind'] : FinanceDocumentKind::ExecutiveSummary->value;
            $url = $sources[$kind]['url'] ?? null;
            $items[] = new ReportDifferenceItem(
                document: $sources[$kind]['label'] ?? FinanceDocumentKind::tryFrom($kind)?->label() ?? 'Report',
                family: $this->family($row),
                severity: $row['severity'],
                kind: $row['kind'],
                line: $labels[$row['line_code']] ?? null,
                fiscalYear: ($row['fiscal_year'] ?? '') !== '' ? (int) $row['fiscal_year'] : null,
                message: $row['message'],
                difference: ($row['difference'] ?? '') !== '' ? $row['difference'] : null,
                sourceUrl: $url !== null && $page !== null && $kind === FinanceDocumentKind::ExecutiveSummary->value ? $url.'#page='.$page : $url,
            );
        }
        usort($items, fn (ReportDifferenceItem $a, ReportDifferenceItem $b) => [array_search($a->family, self::FAMILIES, true), $a->severity === 'error' ? 0 : 1]
            <=> [array_search($b->family, self::FAMILIES, true), $b->severity === 'error' ? 0 : 1]);

        return $items;
    }

    /** @return Builder<FinanceDocument> */
    private function documents()
    {
        return FinanceDocument::query()->where('availability', FinanceAvailability::Available);
    }

    /** @return list<array<string, string>> */
    private function findings(int $year): array
    {
        return array_values(array_filter($this->issues->yearRows($year), fn (array $row): bool => in_array($row['document_kind'] ?? '', ['', FinanceDocumentKind::ExecutiveSummary->value], true)
            && ($row['severity'] !== 'info' || $this->family($row) === 'between_reports')));
    }

    /** @param array<string, string> $row */
    private function family(array $row): string
    {
        return in_array($row['family'] ?? '', self::FAMILIES, true) ? $row['family'] : 'reading';
    }

    /** @return array<string, array<string, int>> Keyed by "municipality id|report year" */
    private function statusCounts(?int $townId = null, ?int $year = null): array
    {
        $rows = DB::table('finance_figures as f')
            ->join('finance_documents as d', 'd.id', '=', 'f.finance_document_id')
            ->when($townId !== null, fn ($query) => $query->where('f.municipality_id', $townId)->where('d.fiscal_year', $year))
            ->groupBy('f.municipality_id', 'd.fiscal_year', 'f.status')
            ->selectRaw("f.municipality_id, d.fiscal_year, f.status, count(*) as total, count(*) filter (where f.note like 'Corroborated%') as corroborated")
            ->get();
        $counts = [];
        foreach ($rows as $row) {
            $key = $row->municipality_id.'|'.$row->fiscal_year;
            $counts[$key][$row->status] = (int) $row->total;
            $counts[$key]['corroborated'] = ($counts[$key]['corroborated'] ?? 0) + (int) $row->corroborated;
        }

        return $counts;
    }
}
