<?php

namespace App\Queries;

use App\Data\AskWishes;
use App\Data\AskWishItem;
use Illuminate\Support\Facades\DB;

/**
 * Public aggregate Business Wish Word Cloud tallies for Ask Kita (labels and counts only, never private reasons or
 * submitter hashes). Shares the same public snapshot shown on Home's Word Cloud and Economy's Community Wishes. A wished
 * Business Type is shown beside its active businesses in the wish town's latest year (metrics.md M17), counted from
 * stats_area_year while simulated records are on.
 */
final class AskWishesQuery
{
    public function __construct(private readonly SampleWishesQuery $sampleWishes) {}

    public function get(?string $kind = null, int $limit = 15): ?AskWishes
    {
        $snapshot = $this->sampleWishes->get();

        if ($snapshot === null || $snapshot->items === []) {
            return null;
        }

        $active = $this->activeByType($snapshot->townCode, $snapshot->items);
        $items = [];

        foreach ($snapshot->items as $item) {
            [$itemKind, $code] = explode(':', $item['id'], 2);
            $normalizedKind = $itemKind === 'specific' ? 'specific' : 'type';

            if ($kind !== null && $kind !== 'all' && $normalizedKind !== $kind) {
                continue;
            }

            $items[] = new AskWishItem(
                label: $item['label'],
                count: $item['count'],
                kind: $normalizedKind,
                active: $normalizedKind === 'type' ? ($active[$code] ?? null) : null,
            );
        }

        $total = array_sum(array_map(fn (AskWishItem $item): int => $item->count, $items));

        return new AskWishes(
            town: $snapshot->townName,
            asOf: $snapshot->asOf,
            period: $snapshot->period,
            sourceLabel: $snapshot->source,
            items: array_slice($items, 0, max(1, min(30, $limit))),
            totalWishes: $total,
        );
    }

    /**
     * Active businesses per wished Business Type code in the wish town's latest year; empty while simulated records are off.
     *
     * @param  list<array{id: string, label: string, count: int}>  $items
     * @return array<string, int>
     */
    private function activeByType(string $townCode, array $items): array
    {
        $codes = array_values(array_filter(array_map(
            fn (array $item): ?string => str_starts_with($item['id'], 'types:') ? substr($item['id'], 6) : null,
            $items,
        )));
        $year = config('cagayan.simulated') ? DB::table('stats_area_year')->max('year') : null;

        if ($year === null || $codes === []) {
            return [];
        }

        return array_map('intval', DB::table('stats_area_year as s')
            ->join('barangays as b', 'b.id', '=', 's.barangay_id')
            ->join('municipalities as m', 'm.id', '=', 'b.municipality_id')
            ->join('business_types as t', 't.id', '=', 's.business_type_id')
            ->where('m.psgc_code', $townCode)
            ->where('s.year', $year)
            ->whereIn('t.code', $codes)
            ->groupBy('t.code')
            ->selectRaw('t.code, sum(s.active_count) as active')
            ->pluck('active', 'code')
            ->all());
    }
}
