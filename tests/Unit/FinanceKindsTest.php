<?php

use App\Services\FinanceReportIssues;
use Illuminate\Support\Facades\File;

/** @return array<string, string> Every finding kind in tools/coa/parsing/models.py with its severity. */
function parserKinds(): array
{
    preg_match_all('/^\s+"(\w+)": \("\w+", "(error|warning|info)"\),\r?$/m', File::get(base_path('tools/coa/parsing/models.py')), $matches);

    return array_combine($matches[1], $matches[2]);
}

it('decides for every parser warning whether it holds sign-off', function () {
    // Shown for review without holding sign-off. A new warning kind fails here until someone decides which list it joins.
    $advisory = [
        'cell_unexplained', 'implausible_change', 'municipality_unconfirmed', 'page_without_text', 'read_with_fallback_engine',
        'budget_order_mismatch', 'change_mismatch', 'column_order_changed', 'header_years_stale', 'identity_text_conflict',
        'minor_difference', 'unexpected_negative', 'unreadable_change', 'blank_cell_placed', 'header_years_swapped',
    ];
    $warnings = array_keys(array_filter(parserKinds(), fn (string $severity) => $severity === 'warning'));

    expect($warnings)->not->toBeEmpty()
        ->and(array_intersect($advisory, FinanceReportIssues::BLOCKING_WARNINGS))->toBe([])
        ->and([...FinanceReportIssues::BLOCKING_WARNINGS, ...$advisory])->toEqualCanonicalizing($warnings);
});

it('holds automatic sign-off for a figure placed by its position on the page, which a person may confirm', function () {
    $issue = ['severity' => 'warning', 'kind' => 'read_by_position', 'line' => 'budget.allotments_continuing',
        'message' => 'Placed by position.', 'location' => 'page 1', 'fiscal_year' => 2019];
    $issues = new FinanceReportIssues;

    expect($issues->blocksAutomaticSignOff($issue, 'budget.allotments_continuing', 2019))->toBeTrue()
        ->and($issues->blocksAutomaticSignOff($issue, 'budget.allotments_continuing', 2020))->toBeFalse()
        ->and($issues->blocksAutomaticSignOff($issue, 'position.assets', 2019))->toBeFalse()
        ->and($issues->blocksPersonSignOff($issue, 'budget.allotments_continuing', 2019))->toBeFalse();
});

it('holds automatic sign-off for every figure when the column headings were placed by position', function () {
    $issue = ['severity' => 'warning', 'kind' => 'read_by_position', 'line' => '',
        'message' => 'Headings placed by position.', 'location' => 'page 1'];
    $issues = new FinanceReportIssues;

    expect($issues->blocksAutomaticSignOff($issue, 'position.assets', 2017))->toBeTrue()
        ->and($issues->blocksAutomaticSignOff($issue, 'performance.expenses', 2016))->toBeTrue()
        ->and($issues->blocksPersonSignOff($issue, 'position.assets', 2017))->toBeFalse();
});

it('lets a person past position findings only: every other blocking finding still refuses them', function (string $kind, string $severity) {
    $issue = ['severity' => $severity, 'kind' => $kind, 'line' => '', 'message' => 'Inspect.', 'location' => 'page 1'];
    $issues = new FinanceReportIssues;

    expect($issues->blocksPersonSignOff($issue, 'position.assets', 2017))->toBeTrue()
        ->and(FinanceReportIssues::PERSON_CONFIRMS)->toBe(['read_by_position']);
})->with([
    ['line_not_found', 'warning'], ['digits_unconfirmed', 'warning'], ['header_years_missing', 'warning'],
    ['header_years_repeated', 'warning'], ['engine_failed', 'warning'], ['blank_cell', 'error'],
]);
