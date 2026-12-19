<?php

use App\Enums\FinanceFigureStatus;
use App\Enums\FinanceVerification;
use App\Models\FinanceFigure;
use App\Models\Municipality;
use App\Models\User;
use App\Services\FinanceSignOff;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('refuses a sign-off by the person who entered the figure', function () {
    $clerk = User::factory()->create();
    $figure = FinanceFigure::factory()->manual()->create(['entered_by' => $clerk->id]);

    expect(fn () => app(FinanceSignOff::class)->verify($figure, $clerk, '2026-10-28', FinanceVerification::Person))->toThrow(DomainException::class);

    app(FinanceSignOff::class)->verify($figure, User::factory()->create(), '2026-10-28', FinanceVerification::Person);
    expect($figure->refresh()->status)->toBe(FinanceFigureStatus::Verified);
});

it('allows only one verified figure per town, year, line, and basis', function () {
    $town = Municipality::factory()->create();
    FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2024, '100.00')->create();

    expect(fn () => FinanceFigure::factory()->manual()->verified()->for($town)->line('performance.revenue', 2024, '101.00')->create())
        ->toThrow(QueryException::class);
});

it('lets a manual correction outrank every report', function () {
    $town = Municipality::factory()->create();
    $parsed = FinanceFigure::factory()->for($town)->line('performance.revenue', 2024, '100.00')->create();
    $correction = FinanceFigure::factory()->manual()->for($town)->line('performance.revenue', 2024, '110.00')->create();
    $signOff = app(FinanceSignOff::class);

    $signOff->verify($correction, null, '2026-10-28', FinanceVerification::Person);
    $signOff->verify($parsed, null, '2026-10-29', FinanceVerification::Corroborated);

    expect($correction->refresh()->status)->toBe(FinanceFigureStatus::Verified)
        ->and($parsed->refresh()->status)->toBe(FinanceFigureStatus::Superseded);
});

it('rejects a figure without publishing it', function () {
    $figure = FinanceFigure::factory()->create();

    app(FinanceSignOff::class)->reject($figure, null, '2026-10-28', 'Columns swapped in the report');

    expect($figure->refresh()->status)->toBe(FinanceFigureStatus::Rejected)
        ->and($figure->note)->toBe('Columns swapped in the report');
});

it('refuses a verified figure that does not say how it was checked, and a pending one that does', function (array $attributes) {
    $figure = FinanceFigure::factory()->create();

    expect(fn () => DB::table('finance_figures')->where('id', $figure->id)->update($attributes))->toThrow(QueryException::class);
})->with([
    'verified without a method' => [['status' => 'verified', 'reviewed_on' => '2026-12-19', 'verification' => null]],
    'pending with a method' => [['verification' => 'person']],
]);
