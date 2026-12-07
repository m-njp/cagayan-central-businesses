<?php

use App\Data\AskFigureQuestion;
use App\Data\AskFigureRow;
use App\Models\FinanceFigure;
use App\Models\FinanceLine;
use App\Models\Municipality;
use App\Queries\AskFinanceContextQuery;
use App\Services\AskFigureIntent;
use App\Services\RefreshFinanceMetrics;

beforeEach(function () {
    FinanceLine::factory()->create(['code' => 'performance.revenue', 'label' => 'Income', 'sort' => 1]);
    FinanceLine::factory()->create(['code' => 'performance.surplus', 'label' => 'Net Income', 'source' => 'derived', 'sort' => 3]);
});

function askQuestion(array $townIds, string $line, int $from, int $to, bool $span = false, bool $ranking = false): AskFigureQuestion
{
    return new AskFigureQuestion($townIds, [$line], $from, $to, $span, $ranking);
}

/** @param  list<AskFigureRow>  $rows */
function askRow(array $rows, string $town, int $year): ?AskFigureRow
{
    return collect($rows)->first(fn (AskFigureRow $row): bool => $row->town === $town && $row->fiscalYear === $year);
}

it('quotes verified figures only and calls a pending year not available, never zero', function () {
    $town = Municipality::factory()->create(['name' => 'Alpha']);
    FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2024, '1000.00')->create();
    FinanceFigure::factory()->for($town)->line('performance.revenue', 2025, '987654.32')->create();
    app(RefreshFinanceMetrics::class)->handle();

    $context = app(AskFinanceContextQuery::class)->get(askQuestion([$town->id], 'performance.revenue', 2024, 2025));

    expect(askRow($context->rows, 'Alpha', 2024)?->value)->toBe('1000.00')
        ->and(askRow($context->rows, 'Alpha', 2025))->toBeNull()
        ->and($context->notAvailable)->toContain('Alpha, Income, FY2025')
        ->and(json_encode($context))->not->toContain('987654.32');
});

it('computes the change over a named span in SQL, without bridging the years between', function () {
    $town = Municipality::factory()->create(['name' => 'Alpha']);
    FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2021, '1000.00')->create();
    FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2024, '1265.00')->create();
    app(RefreshFinanceMetrics::class)->handle();

    $context = app(AskFinanceContextQuery::class)->get(askQuestion([$town->id], 'performance.revenue', 2021, 2024, span: true));

    // 1265.00 - 1000.00 = 265.00; 265.00 / |1000.00| x 100 = 26.5 (M26, named span).
    expect($context->spans)->toHaveCount(1)
        ->and($context->spans[0]->change)->toBe('265.00')
        ->and($context->spans[0]->percentChange)->toBe('26.5')
        ->and(askRow($context->rows, 'Alpha', 2024)?->change)->toBeNull()
        ->and($context->notAvailable)->toContain('Alpha, Income, FY2022', 'Alpha, Income, FY2023');
});

it('gives no span when the two years were reported under different definitions', function () {
    $town = Municipality::factory()->create();
    FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2021, '1000.00')->create();
    FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2024, '1265.00')->create(['definition_variant' => 'restated_scope']);
    app(RefreshFinanceMetrics::class)->handle();

    $context = app(AskFinanceContextQuery::class)->get(askQuestion([$town->id], 'performance.revenue', 2021, 2024, span: true));

    expect($context->spans)->toBe([]);
});

it('ranks Income among reporting towns with ties sharing a place, and labels the province total by its coverage', function () {
    $towns = collect(['Alpha' => '300.00', 'Beta' => '300.00', 'Gamma' => '100.00'])
        ->map(fn (string $value, string $name) => tap(Municipality::factory()->create(['name' => $name]), fn (Municipality $town) => FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2025, $value)->create()));
    app(RefreshFinanceMetrics::class)->handle();

    $context = app(AskFinanceContextQuery::class)->get(askQuestion([], 'performance.revenue', 2025, 2025, ranking: true));

    $sum = askRow($context->rows, 'Sum of Reporting Towns', 2025);
    expect(collect($context->rows)->whereNotNull('rank')->mapWithKeys(fn (AskFigureRow $row) => [$row->town => [$row->rank, $row->rankedOf]])->all())
        ->toBe(['Alpha' => [1, 3], 'Beta' => [1, 3], 'Gamma' => [3, 3]])
        ->and($sum?->value)->toBe('700.00')
        ->and($sum?->reportingTowns)->toBe(3)
        ->and($sum?->rank)->toBeNull();
});

it('links each figure to its stored report at the cited page', function () {
    $town = Municipality::factory()->create(['name' => 'Alpha']);
    $figure = FinanceFigure::factory()->verified()->for($town)->line('performance.revenue', 2024, '1000.00')->create(['location' => 'page 2']);
    app(RefreshFinanceMetrics::class)->handle();

    $context = app(AskFinanceContextQuery::class)->get(askQuestion([$town->id], 'performance.revenue', 2024, 2024));

    expect(askRow($context->rows, 'Alpha', 2024)?->sourceUrl)->toBe(route('public.finance-sources.show', $figure->public_id, absolute: false).'#page=2');
});

it('reads towns, lines and years from the words of a question', function () {
    $tuguegarao = Municipality::factory()->create(['name' => 'Tuguegarao City']);
    $santoNino = Municipality::factory()->create(['name' => 'Santo Niño']);
    $lalLo = Municipality::factory()->create(['name' => 'Lal-Lo']);
    $intent = app(AskFigureIntent::class);
    $last = (int) config('cagayan.performance.last_year');

    $span = $intent->read('What is the increase of Tuguegarao income from 2021 to 2024?');
    $single = $intent->read('Why did Sto. Nino net income drop in FY2023?');

    expect([$span?->townIds, $span?->lineCodes, $span?->fromYear, $span?->toYear, $span?->namedSpan])
        ->toBe([[$tuguegarao->id], ['performance.revenue'], 2021, 2024, true])
        ->and([$single?->townIds, $single?->lineCodes, $single?->fromYear, $single?->toYear])
        ->toBe([[$santoNino->id], ['performance.surplus'], 2023, min($last, 2023 + config('cagayan.ask.follow_years'))])
        ->and($intent->read('How is Lallo doing?')?->lineCodes)->toBe(config('cagayan.ask.figure_default_lines'))
        ->and($intent->read('How is Lallo doing?')?->townIds)->toBe([$lalLo->id])
        ->and($intent->read('Which town has the highest income?')?->ranking)->toBeTrue()
        ->and([$intent->read('Which town had the highest income in 2022?')?->fromYear, $intent->read('Which town had the highest income in 2022?')?->toYear])->toBe([2022, 2022])
        ->and($intent->read('What is Kita?'))->toBeNull()
        ->and($intent->read('What does Kita show about Tuguegarao?')?->lineCodes)->toBe(config('cagayan.ask.figure_default_lines'))
        ->and($intent->read('Magkano ang kita ng Tuguegarao?')?->lineCodes)->toBe(['performance.revenue'])
        ->and($intent->read('How much more did Tuguegarao owe than Lallo?')?->lineCodes)->toBe(['position.liabilities'])
        ->and($intent->continues('What can you say about Project Kita?'))->toBeFalse()
        ->and($intent->continues('Why did it drop?'))->toBeTrue()
        ->and($intent->read('Paano mag-apply ng business permit sa Tuguegarao?'))->toBeNull()
        ->and($intent->read('What is net income?'))->toBeNull();
});
