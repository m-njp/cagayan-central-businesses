<?php

namespace App\Queries;

use App\Data\Pagination;
use App\Data\SelectOption;
use App\Data\WorkspaceTable;
use App\Models\BusinessType;
use App\Models\Municipality;
use Illuminate\Support\Facades\DB;

final class CommunityWishesQuery
{
    /** @return array{table: WorkspaceTable, summary: array{townName: string, items: list<array{id: string, label: string, count: int}>}} */
    public function get(?string $town, ?string $category): array
    {
        $scope = DB::table('wishes as w')->join('municipalities as m', 'm.id', '=', 'w.municipality_id')
            ->leftJoin('business_types as b', 'b.id', '=', 'w.business_type_id')
            ->when($town, fn ($query) => $query->where('m.psgc_code', $town))
            ->when($category, fn ($query) => $query->where('b.code', $category));

        $results = (clone $scope)
            ->selectRaw("m.name as town, COALESCE(b.name, 'Unspecified Type') as category, COUNT(*) as count")
            ->groupBy('m.psgc_code', 'm.name', 'b.id', 'b.name')->orderByDesc('count')->orderBy('m.name')->orderBy('b.id')
            ->paginate(20)->withQueryString();
        $towns = Municipality::query()->orderBy('name')->get(['psgc_code', 'name']);
        $items = $scope->whereNotNull('b.id')
            ->selectRaw('b.code, b.name, COUNT(*) as count')
            ->groupBy('b.code', 'b.name')->orderByDesc('count')->orderBy('b.name')->orderBy('b.code')
            ->limit(18)->get();

        return [
            'table' => new WorkspaceTable(
                array_values(array_map(fn ($row) => ['town' => (string) $row->town, 'category' => (string) $row->category, 'count' => (int) $row->count], $results->items())),
                Pagination::from($results),
                array_values($towns->map(fn ($municipality) => new SelectOption($municipality->psgc_code, $municipality->name))->all()),
                array_values(BusinessType::query()->orderBy('name')->get(['code', 'name'])->map(fn ($type) => new SelectOption($type->code, $type->name))->all()),
                ['town' => $town, 'category' => $category],
            ),
            'summary' => [
                'townName' => $towns->firstWhere('psgc_code', $town)->name ?? 'All of Cagayan',
                'items' => array_values($items->map(fn ($item) => [
                    'id' => (string) $item->code,
                    'label' => (string) $item->name,
                    'count' => (int) $item->count,
                ])->all()),
            ],
        ];
    }
}
