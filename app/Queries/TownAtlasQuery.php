<?php

namespace App\Queries;

use App\Data\TownAtlas;
use App\Data\TownFigure;
use App\Data\TownProfile;
use Illuminate\Support\Facades\DB;

/** Every town with its newest checked population, and a province total only when every town shares one census year. */
final class TownAtlasQuery
{
    public function get(): TownAtlas
    {
        /** @var list<object> $rows */
        $rows = DB::select(<<<'SQL'
            with latest as (
                select distinct on (municipality_id) municipality_id, year, value, source_url
                from town_facts
                where checked_on is not null and source_url is not null and measure = 'population'
                order by municipality_id, year desc
            )
            select m.psgc_code, m.name, m.kind,
                l.value as population, l.year as population_year, l.source_url as population_source,
                case when count(l.value) over () = count(*) over () and min(l.year) over () = max(l.year) over ()
                    then sum(l.value) over () end as total,
                max(l.year) over () as total_year,
                case when count(l.source_url) over () = count(*) over () and min(l.source_url) over () = max(l.source_url) over ()
                    then max(l.source_url) over () end as total_source
            from municipalities m
            left join latest l on l.municipality_id = m.id
            order by m.name
            SQL);

        $first = isset($rows[0]) ? (array) $rows[0] : [];

        return new TownAtlas(
            towns: array_map(function (object $row): TownProfile {
                $town = (array) $row;

                return new TownProfile(
                    code: (string) $town['psgc_code'],
                    name: (string) $town['name'],
                    kind: (string) $town['kind'],
                    population: TownFigure::fromNullable($town['population'], $town['population_year'], $town['population_source']),
                );
            }, $rows),
            province: new TownProfile(
                code: '0201500000',
                name: 'Cagayan',
                kind: 'province',
                population: TownFigure::fromNullable($first['total'] ?? null, $first['total_year'] ?? null, $first['total_source'] ?? null),
            ),
        );
    }
}
