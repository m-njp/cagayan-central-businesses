<?php

use App\Models\FinanceDocument;
use App\Models\Municipality;
use App\Models\User;
use App\Services\FinanceReportIssues;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->evidenceRoot = storage_path('framework/testing/report-differences-printout-'.Str::uuid());
    File::ensureDirectoryExists($this->evidenceRoot.'/issues');
    $this->app->instance(FinanceReportIssues::class, new FinanceReportIssues($this->evidenceRoot));
    // One real registered report, so its stored PDF page resolves as it does in production.
    $source = collect(array_map('str_getcsv', file(base_path('data/towns/executive-summaries/sources.csv'), FILE_IGNORE_NEW_LINES)))
        ->first(fn (array $row) => $row[0] === '2017' && $row[2] === 'Lasam');
    $this->lasam = Municipality::factory()->create(['psgc_code' => $source[1], 'name' => 'Lasam']);
    $this->abulug = Municipality::factory()->create(['psgc_code' => '0201501000', 'name' => 'Abulug']);
    Municipality::factory()->create(['psgc_code' => '0201502000', 'name' => 'Alcala']);
    FinanceDocument::factory()->for($this->lasam)->create([
        'fiscal_year' => 2017, 'file' => 'executive-summaries/'.$source[3], 'sha256' => $source[6],
    ]);
    FinanceDocument::factory()->for($this->abulug)->create(['fiscal_year' => 2017]);
    $handle = fopen($this->evidenceRoot.'/issues/2017.csv', 'w');
    fputcsv($handle, ['psgc_code', 'reported_in_year', 'severity', 'kind', 'family', 'line_code', 'message', 'location', 'document_kind', 'document_sha256', 'fiscal_year', 'printed', 'expected', 'difference'], escape: '');
    foreach ([
        [$this->lasam, 'error', 'balance_mismatch', 'report', 'position.assets', 'Assets do not balance', 'page 2', '2017', '-1500.25'],
        [$this->lasam, 'info', 'restated', 'between_reports', 'performance.revenue', '2016 was restated', 'page 1', '2016', '12.00'],
        [$this->lasam, 'error', 'engine_disagreement', 'reading', 'performance.revenue', 'Not confirmed by pdfium', 'page 1', '2017', ''],
        [$this->abulug, 'warning', 'change_mismatch', 'report', 'performance.expenses', 'The change column does not add up', 'page 1', '2017', ''],
    ] as [$town, $severity, $kind, $family, $line, $message, $location, $fiscalYear, $difference]) {
        fputcsv($handle, [$town->psgc_code, 2017, $severity, $kind, $family, $line, $message, $location, 'executive_summary', '', $fiscalYear, '', '', $difference], escape: '');
    }
    fclose($handle);
});

afterEach(function () {
    if (str_starts_with($this->evidenceRoot, storage_path('framework/testing/report-differences-printout-'))) {
        File::deleteDirectory($this->evidenceRoot);
    }
});

it('prints every municipality with a report for the year, in the chosen categories only', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('capitol.report-differences.printout', ['year' => 2017, 'families' => ['report']]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('capitol/report-differences/printout/index')
            ->where('printout.year', 2017)
            ->where('printout.families', ['report'])
            // Alcala has no 2017 report, so it is not printed; the rest are in name order.
            ->where('printout.towns.0.town', 'Abulug')
            ->where('printout.towns.1.town', 'Lasam')
            ->has('printout.towns', 2)
            ->has('printout.towns.1.items', 1)
            ->where('printout.towns.1.items.0.kind', 'balance_mismatch')
            ->where('printout.towns.1.items.0.difference', '-1500.25')
            ->where('printout.towns.1.items.0.sourceUrl', fn (string $link) => str_ends_with($link, '#page=2'))
            ->where('printout.towns.0.items.0.difference', null));
});

it('prints one municipality with both categories', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('capitol.report-differences.printout', [
            'year' => 2017, 'town' => $this->lasam->psgc_code, 'families' => ['report', 'between_reports'],
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('printout.towns', 1)
            ->where('printout.towns.0.town', 'Lasam')
            // Extraction Limits are never printed.
            ->where('printout.towns.0.items', fn ($items) => collect($items)->pluck('family')->all() === ['report', 'between_reports']));
});

it('requires a report year and at least one printable category', function (array $query, string $field) {
    $this->actingAs(User::factory()->create())
        ->getJson(route('capitol.report-differences.printout', $query))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'no year' => [['families' => ['report']], 'year'],
    'no category' => [['year' => 2017], 'families'],
    'extraction limits' => [['year' => 2017, 'families' => ['reading']], 'families.0'],
    'unknown town' => [['year' => 2017, 'town' => '0201599000', 'families' => ['report']], 'town'],
]);

it('is part of the Capitol workspace only', function () {
    $query = ['year' => 2017, 'families' => ['report']];
    $this->get(route('capitol.report-differences.printout', $query))->assertNotFound();
    $this->actingAs(User::factory()->withoutRole()->create())
        ->get(route('capitol.report-differences.printout', $query))->assertForbidden();
});
