<?php

namespace Database\Seeders;

use App\Models\BusinessType;
use App\Models\Municipality;
use App\Models\Wish;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demo wishes for Tuguegarao City and key Cagayan municipalities. Tuguegarao City uses the exact type counts from
 * data/economic-performance/demo.php so Home, Economy and Capitol Community Wishes agree. Fixed counts keep every
 * laptop identical.
 */
class WishSeeder extends Seeder
{
    /**
     * Distinct wish profiles for other Cagayan towns so Capitol Community Wishes has realistic town-to-town variance.
     *
     * @var array<string, array<string, int>>
     */
    private const array MUNICIPALITY_WISHES = [
        // Aparri: port town wishing for retail, banking, health and lodging.
        '0201505000' => ['grocery' => 44, 'pharmacy' => 38, 'bank' => 31, 'hardware-store' => 25, 'clinic' => 19, 'hotel' => 16, 'coffee-shop' => 14, 'dental-clinic' => 11, 'bakery' => 8, 'auto-repair' => 6],
        // Solana: agricultural & commuter town near Tuguegarao.
        '0201527000' => ['pharmacy' => 36, 'agri-supply' => 32, 'hardware-store' => 26, 'grocery' => 22, 'bakery' => 17, 'clinic' => 14, 'rice-mill' => 11, 'water-refilling' => 9, 'auto-repair' => 7],
        // Peñablanca: tourism and suburban growth next to Tuguegarao.
        '0201519000' => ['coffee-shop' => 34, 'restaurant' => 29, 'pharmacy' => 25, 'hotel' => 21, 'gym' => 16, 'grocery' => 13, 'bakery' => 10, 'laundry' => 7],
        // Baggao: large farming municipality.
        '0201506000' => ['agri-supply' => 39, 'pharmacy' => 33, 'bank' => 24, 'hardware-store' => 21, 'clinic' => 18, 'rice-mill' => 15, 'veterinary-clinic' => 12, 'grocery' => 9],
        // Lal-Lo: airport & regional hub.
        '0201516000' => ['hotel' => 32, 'restaurant' => 27, 'coffee-shop' => 23, 'pharmacy' => 20, 'bank' => 17, 'grocery' => 14, 'auto-repair' => 9, 'laundry' => 6],
        // Tuao: western agricultural hub.
        '0201528000' => ['agri-supply' => 31, 'hardware-store' => 25, 'pharmacy' => 22, 'grocery' => 18, 'clinic' => 15, 'rice-mill' => 12, 'school-supplies' => 8],
        // Gattaran: northern valley hub.
        '0201513000' => ['pharmacy' => 29, 'grocery' => 24, 'agri-supply' => 20, 'bank' => 16, 'hardware-store' => 13, 'dental-clinic' => 10, 'bakery' => 7],
        // Sanchez Mira: northwestern commercial town.
        '0201522000' => ['grocery' => 28, 'pharmacy' => 24, 'coffee-shop' => 19, 'bank' => 15, 'hardware-store' => 12, 'gym' => 9, 'repair-shop' => 6],
        // Gonzaga: northeastern coastal & eco-tourism town.
        '0201514000' => ['hotel' => 26, 'pharmacy' => 22, 'restaurant' => 18, 'grocery' => 15, 'bank' => 11, 'hardware-store' => 8, 'bakery' => 5],
        // Claveria: western coastal town.
        '0201511000' => ['pharmacy' => 25, 'grocery' => 21, 'bank' => 17, 'hotel' => 14, 'clinic' => 11, 'hardware-store' => 9, 'coffee-shop' => 6],
    ];

    public function run(): void
    {
        $demoTown = (string) config('cagayan.performance.demo_town');
        $demoCounts = array_column((require base_path('data/economic-performance/demo.php'))['wishes']['types'], 'count', 'id');
        $byTown = [$demoTown => $demoCounts] + self::MUNICIPALITY_WISHES;

        $towns = Municipality::query()->whereIn('psgc_code', array_keys($byTown))->pluck('id', 'psgc_code');
        $types = BusinessType::query()->pluck('id', 'code');

        Wish::query()->where('submitter_hash', 'like', 'seed-%')->delete();

        $now = now();
        $rows = [];
        foreach ($byTown as $psgc => $counts) {
            if (! isset($towns[$psgc])) {
                continue;
            }
            $townId = (int) $towns[$psgc];
            foreach ($counts as $code => $count) {
                if (! isset($types[$code])) {
                    continue;
                }
                $typeId = (int) $types[$code];
                for ($index = 1; $index <= $count; $index++) {
                    $rows[] = [
                        'municipality_id' => $townId,
                        'business_type_id' => $typeId,
                        'specific_business' => null,
                        'reason' => null,
                        'submitter_hash' => "seed-{$psgc}-{$code}-{$index}",
                        'network_hash' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('wishes')->insert($chunk);
        }
    }
}
