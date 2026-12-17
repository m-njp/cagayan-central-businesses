<?php

namespace App\Queries;

use App\Actions\RemoveFinanceUpload;
use App\Data\FinanceUploadRow;
use App\Data\FinanceUploadTask;
use App\Enums\FinanceFigureStatus;
use App\Models\FinanceFigure;
use App\Models\FinanceLine;
use App\Models\FinanceUpload;
use App\Models\Municipality;
use App\Services\FinanceParsingProgress;
use App\Services\FinanceReportIssues;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class FinanceUploadQuery
{
    /** @return list<FinanceUploadRow> */
    public function listing(Municipality $town, int $year): array
    {
        return $this->rows($this->recent($town, $year));
    }

    /** @return Collection<int, FinanceUpload> */
    public function recent(Municipality $town, int $year): Collection
    {
        return FinanceUpload::query()->where('municipality_id', $town->id)->where('fiscal_year', $year)
            ->latest()->limit(5)->get();
    }

    /**
     * @param  Collection<int, FinanceUpload>  $uploads
     * @return list<FinanceUploadRow>
     */
    public function rows(Collection $uploads): array
    {
        return array_values($uploads->map($this->row(...))->all());
    }

    private function row(FinanceUpload $upload): FinanceUploadRow
    {
        $stale = $upload->isStale();
        $label = match (true) {
            $stale => 'Failed',
            $this->notAccepted($upload) => 'Not Accepted',
            default => $upload->status->label(),
        };

        return new FinanceUploadRow($upload->public_id, $upload->original_name,
            $stale ? 'failed' : $upload->status->value, $label, $upload->figures,
            $upload->created_at->timezone((string) config('cagayan.display_timezone'))->format('Y-m-d H:i'),
            app(RemoveFinanceUpload::class)->refusal($upload) === null);
    }

    private function notAccepted(FinanceUpload $upload): bool
    {
        return in_array($upload->progress['errorCode'] ?? null, FinanceReportIssues::REJECTED_KINDS, true);
    }

    /**
     * The figures tools/coa needs to run the cross-report checks on one upload (`cli.py upload --neighbors -`): the same
     * municipality's previous and next reports, and other municipalities' own-year figures for the report year and the
     * year before. Rejected figures never count; per line and year a Verified figure wins, then Pending, then the newest.
     *
     * @return array{previous: ?array{reportYear: int, figures: list<array<string, mixed>>}, following: ?array{reportYear: int, figures: list<array<string, mixed>>}, otherGovernments: list<array<string, mixed>>}
     */
    public function neighbours(FinanceUpload $upload): array
    {
        $year = $upload->fiscal_year;
        $rows = FinanceFigure::query()
            ->join('finance_documents', 'finance_documents.id', '=', 'finance_figures.finance_document_id')
            ->join('municipalities', 'municipalities.id', '=', 'finance_figures.municipality_id')
            ->where('finance_documents.kind', $upload->kind)
            ->where('finance_figures.status', '!=', FinanceFigureStatus::Rejected)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $same) => $same->where('finance_figures.municipality_id', $upload->municipality_id)
                    ->whereIn('finance_documents.fiscal_year', [$year - 1, $year + 1]))
                ->orWhere(fn (Builder $other) => $other->where('finance_figures.municipality_id', '!=', $upload->municipality_id)
                    ->whereColumn('finance_figures.fiscal_year', 'finance_documents.fiscal_year')
                    ->whereIn('finance_figures.fiscal_year', [$year, $year - 1])))
            ->orderByRaw('case finance_figures.status when ? then 0 when ? then 1 else 2 end', [FinanceFigureStatus::Verified->value, FinanceFigureStatus::Pending->value])
            ->orderByDesc('finance_figures.updated_at')->orderByDesc('finance_figures.id')
            ->get(['finance_figures.municipality_id', 'municipalities.name as town', 'finance_documents.fiscal_year as report_year',
                'finance_figures.line_code', 'finance_figures.fiscal_year', 'finance_figures.value', 'finance_figures.definition_variant',
                'finance_figures.location']);

        $reports = [$year - 1 => [], $year + 1 => []];
        $others = [];
        $seen = [];
        foreach ($rows as $row) {
            $reportYear = (int) $row->getAttribute('report_year');
            $key = implode(' ', [$row->municipality_id, $reportYear, $row->line_code, $row->fiscal_year]);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($row->municipality_id === $upload->municipality_id) {
                $reports[$reportYear][] = ['line_code' => $row->line_code, 'fiscal_year' => $row->fiscal_year,
                    'value' => (string) $row->value, 'definition_variant' => $row->definition_variant, 'location' => $row->location];
            } else {
                $others[] = ['town' => (string) $row->getAttribute('town'), 'line_code' => $row->line_code,
                    'fiscal_year' => $row->fiscal_year, 'value' => (string) $row->value];
            }
        }
        $report = fn (int $reportYear): ?array => $reports[$reportYear] === [] ? null : ['reportYear' => $reportYear, 'figures' => $reports[$reportYear]];

        return ['previous' => $report($year - 1), 'following' => $report($year + 1), 'otherGovernments' => $others];
    }

    public function get(FinanceUpload $upload): FinanceUploadTask
    {
        $progress = $upload->progress ?? FinanceParsingProgress::initial('');
        if ($upload->progress === null) {
            $progress['found'] = null;
            $progress['stage'] = $upload->status->value;
        }
        $stale = $upload->isStale();
        $labels = FinanceLine::query()->pluck('label', 'code');
        $progress['rows'] = array_values(array_map(fn (array $row) => $row + ['label' => $labels->get($row['line'], $row['line'])], $progress['rows'] ?? []));
        $message = $upload->message;
        if ($stale) {
            $progress['failedStage'] = $progress['stage'];
            $progress['stage'] = 'failed';
            $progress['errorCode'] = 'parser_interrupted';
            $message = 'Parsing was interrupted or the worker did not start. Retry parsing.';
        }

        return new FinanceUploadTask($upload->public_id, $upload->original_name,
            $stale ? 'failed' : $upload->status->value, $upload->figures, $message, $progress,
            (int) config('cagayan.finances.uploads.poll_ms'), ! $stale && $this->notAccepted($upload));
    }
}
