<?php

use App\Enums\TownMeasure;
use App\Models\Municipality;
use App\Models\TownFact;
use App\Queries\TownAtlasQuery;

function townWith(string $name, array $facts): Municipality
{
    $town = Municipality::factory()->create(['name' => $name]);

    foreach ($facts as [$measure, $year, $value]) {
        TownFact::factory()->verified()->for($town)->measure($measure, $year, $value)->create();
    }

    return $town;
}

it('uses the newest population year', function () {
    townWith('Alpha', [
        [TownMeasure::Population, 2020, 1000],
        [TownMeasure::Population, 2024, 1100],
    ]);

    $alpha = app(TownAtlasQuery::class)->get()->towns[0];

    expect($alpha->population?->value)->toBe('1100.00')
        ->and($alpha->population?->year)->toBe(2024);
});

it('reports a missing population as null, never zero', function () {
    townWith('Alpha', []);

    expect(app(TownAtlasQuery::class)->get()->towns[0]->population)->toBeNull();
});

it('shows a province total only when every town has the figure', function () {
    townWith('Alpha', [[TownMeasure::Population, 2024, 100]]);
    townWith('Beta', [[TownMeasure::Population, 2024, 200]]);

    expect(app(TownAtlasQuery::class)->get()->province->population?->value)->toBe('300.00');
});

it('withholds unchecked figures and keeps the latest verified year', function () {
    $town = townWith('Alpha', [[TownMeasure::Population, 2024, 100]]);
    TownFact::factory()->for($town)->measure(TownMeasure::Population, 2025, 200)->create();

    $alpha = app(TownAtlasQuery::class)->get()->towns[0];

    expect($alpha->population?->value)->toBe('100.00')
        ->and($alpha->population?->year)->toBe(2024);
});

it('does not combine population from different reference years', function () {
    townWith('Alpha', [[TownMeasure::Population, 2024, 100]]);
    townWith('Beta', [[TownMeasure::Population, 2020, 200]]);

    expect(app(TownAtlasQuery::class)->get()->province->population)->toBeNull();
});
