<?php

namespace App\Queries;

use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Ask Kita entries written from the database at index time, so the index knows every finance line, which governments
 * have figures and the Business Categories without anyone copying them by hand. Public names and coverage only:
 * no amount, no business record, no count of businesses (privacy-rules.md, P16). ask:index rebuilds them, and an
 * entry's hash changes whenever its facts do.
 */
final class AskGeneratedKnowledgeQuery
{
    /** COA's Executive Summary headings for each finance line group (design.md, "Executive Summary View"). */
    private const array GROUPS = [
        'position' => 'Financial Condition',
        'totals' => 'Results of Operation',
        'budget' => 'Budget Execution',
        'development' => 'Budget by Sector',
    ];

    /** @return list<array<string, mixed>> */
    public function get(): array
    {
        return [...$this->financeLines(), $this->coverage(), ...$this->categories()];
    }

    /** @return list<array<string, mixed>> */
    private function financeLines(): array
    {
        $coverage = DB::table('stats_finance_year')->whereNotNull('municipality_id')->groupBy('metric')
            ->selectRaw('metric, count(distinct municipality_id) as towns, min(fiscal_year) as first_year, max(fiscal_year) as last_year');

        return array_values(DB::table('finance_lines as l')
            ->leftJoinSub($coverage, 'c', 'c.metric', '=', 'l.code')
            ->where('l.displayed', true)
            ->orderBy('l.sort')
            ->get(['l.code', 'l.label', 'l.group', 'c.towns', 'c.first_year', 'c.last_year'])
            ->map(function (stdClass $line): array {
                $group = self::GROUPS[$line->group] ?? 'Government Finances';
                $held = $line->towns === null
                    ? 'Kita has no verified figures for this line yet.'
                    : "Kita has verified {$line->label} figures for {$line->towns} of the {$this->governments()} governments, from FY{$line->first_year} to FY{$line->last_year}.";

                return [
                    'id' => 'line-'.str_replace('.', '-', $line->code),
                    'title' => $line->label,
                    'text' => "{$line->label} is a line under {$group} in the Executive Summary of each COA Annual Audit Report of a city or municipal government. {$held} Ask for a town's {$line->label} by year, its change, or a comparison between towns.",
                    'asks' => ["What is {$line->label}?", "{$line->label} of a town", "How much is the {$line->label}?"],
                    'page' => 'public.economic-performance',
                    'topic' => 'finances',
                    'section' => "Government Finances > {$group}",
                ];
            })->all());
    }

    /** @return array<string, mixed> */
    private function coverage(): array
    {
        $towns = DB::table('municipalities')->orderBy('name')->get(['name', 'kind']);
        $city = $towns->where('kind', 'city')->pluck('name')->implode(' and ');
        $municipalities = $towns->where('kind', '!=', 'city')->pluck('name');
        $years = DB::table('stats_finance_year')->selectRaw('min(fiscal_year) as first_year, max(fiscal_year) as last_year')->first();
        $span = $years?->first_year === null ? 'Kita has no verified figures yet.' : "Kita holds verified COA figures from FY{$years->first_year} to FY{$years->last_year}.";

        return [
            'id' => 'coverage-governments',
            'title' => 'Governments Kita Covers',
            'text' => "Kita covers the {$towns->count()} city and municipal governments of Cagayan: {$city} and {$municipalities->count()} municipalities, {$municipalities->implode(', ')}. {$span} The Sum of Reporting Towns adds the governments that reported for a year; it is not the Provincial Government's own accounts.",
            'asks' => ['Which towns does Kita cover?', 'How many towns are in Cagayan?', 'What years does Kita have?'],
            'page' => 'public.economic-performance',
            'topic' => 'finances',
            'section' => 'Government Finances',
        ];
    }

    /** @return list<array<string, mixed>> */
    private function categories(): array
    {
        $types = DB::table('business_types')->orderBy('name')->get(['business_category_id', 'name', 'psic_section_name'])->groupBy('business_category_id');

        return array_values(DB::table('business_categories')->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name'])
            ->map(function (stdClass $category) use ($types): array {
                $members = collect($types->get($category->id, []));
                $names = $members->pluck('name')->implode(', ');
                $industries = $members->pluck('psic_section_name')->unique()->implode('; ');

                return [
                    'id' => "category-{$category->code}",
                    'title' => $category->name,
                    'text' => "{$category->name} is a Business Category on Kita's Businesses page.".($names === '' ? '' : " Its Business Types are {$names}, in the PSIC industry {$industries}."),
                    'asks' => ["What businesses are under {$category->name}?", "{$category->name} businesses"],
                    'page' => 'public.businesses.index',
                    'topic' => 'business-categories',
                    'section' => 'Business Categories',
                ];
            })->all());
    }

    private function governments(): int
    {
        return once(fn (): int => DB::table('municipalities')->count());
    }
}
