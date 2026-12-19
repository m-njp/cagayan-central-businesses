<?php

use App\Enums\TownMeasure;
use App\Models\Barangay;
use App\Models\Municipality;
use App\Models\TownFact;
use App\Models\Wish;
use Inertia\Testing\AssertableInertia as Assert;

test('the home page sends only what it renders', function () {
    Municipality::factory()->count(2)->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('public/home/index')
            ->has('overview', fn (Assert $overview) => $overview
                ->hasAll(['atlas', 'barangays', 'finances', 'wishes']))
            ->has('overview.atlas.towns.0', fn (Assert $town) => $town
                ->hasAll(['code', 'name', 'kind', 'population']))
            ->where('simulated', false));
});

test('the home page gives every town its population', function () {
    $town = Municipality::factory()->create();
    TownFact::factory()->verified()->for($town)->measure(TownMeasure::Population, 2024, 5000)->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('overview.atlas.towns.0.code', $town->psgc_code)
            ->where('overview.atlas.towns.0.population.value', '5000.00')
            ->where('overview.atlas.province.population.value', '5000.00'));
});

test('the home page gives Tuguegarao barangays their population, and no others', function () {
    $tuguegarao = Municipality::factory()->create(['psgc_code' => '0201529000']);
    $inCity = Barangay::factory()->for($tuguegarao)->withPopulation(4945)->create();
    Barangay::factory()->withPopulation(100)->create();

    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('overview.barangays', 1)
            ->where('overview.barangays.0.code', $inCity->psgc_code)
            ->where('overview.barangays.0.population.value', '4945'));
});

test('the home page works before any town is loaded', function () {
    $this->get(route('home'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('overview.atlas.towns', [])
            ->where('overview.atlas.province.population', null));
});

test('the home page gives the sample wish cloud its aggregates and no raw submissions', function () {
    $town = Municipality::factory()->create(['psgc_code' => '0201529000']);
    Wish::factory()->for($town)->create(['specific_business' => 'PRIVATE COMPANY SENTINEL', 'reason' => 'PRIVATE REASON SENTINEL']);

    $this->get(route('home'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('overview.wishes.source', 'Sample Data')
            ->has('overview.wishes.items', 32)
            ->where('overview.wishes.items.0', ['id' => 'types:pharmacy', 'label' => 'Pharmacy', 'count' => 94]))
        ->assertDontSee('PRIVATE COMPANY SENTINEL')->assertDontSee('PRIVATE REASON SENTINEL');
});
