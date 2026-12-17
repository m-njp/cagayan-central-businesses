<?php

use App\Models\BusinessType;
use App\Models\Municipality;
use App\Models\Wish;
use Database\Seeders\BusinessTypeSeeder;
use Database\Seeders\MunicipalitySeeder;
use Database\Seeders\WishSeeder;

it('matches demo.php for Tuguegarao City, seeds other towns, and preserves non-seeded wishes on rerun', function () {
    $this->seed([MunicipalitySeeder::class, BusinessTypeSeeder::class]);

    $tuguegarao = Municipality::query()->where('psgc_code', config('cagayan.performance.demo_town'))->sole();
    $pharmacy = BusinessType::query()->where('code', 'pharmacy')->sole();
    $residentWish = Wish::factory()->for($tuguegarao)->for($pharmacy)->create(['submitter_hash' => str_repeat('a', 64)]);

    $this->seed(WishSeeder::class);
    $firstTotal = Wish::query()->count();

    $demoTypes = array_column((require base_path('data/economic-performance/demo.php'))['wishes']['types'], 'count', 'id');
    $tuguegaraoSeeded = Wish::query()
        ->where('municipality_id', $tuguegarao->id)
        ->where('submitter_hash', 'like', 'seed-%')
        ->count();
    $townsWithWishes = Wish::query()->distinct('municipality_id')->count('municipality_id');

    expect($tuguegaraoSeeded)->toBe(array_sum($demoTypes))
        ->and($townsWithWishes)->toBeGreaterThan(5)
        ->and(Wish::query()->whereKey($residentWish->id)->exists())->toBeTrue();

    // Rerunning replaces seeded rows cleanly without duplicating them or removing resident submissions.
    $this->seed(WishSeeder::class);

    expect(Wish::query()->count())->toBe($firstTotal)
        ->and(Wish::query()->whereKey($residentWish->id)->exists())->toBeTrue();
});
