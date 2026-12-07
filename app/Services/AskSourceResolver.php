<?php

namespace App\Services;

use App\Data\AskBusinessCounts;
use App\Data\AskFigureRow;
use App\Data\AskFinanceContext;
use App\Data\AskSource;
use App\Data\AskTable;
use App\Data\AskWishes;
use Illuminate\Support\Str;

/**
 * Separates real data-backed sources (COA PDF report pages, system business/wish datasets, verified external guides)
 * from honest page navigation links (such as "See Word Cloud on Home"). Internal glossary and site-usage blurbs never
 * masquerade as document citations.
 */
final class AskSourceResolver
{
    private const array PAGE_LINK_LABELS = [
        'home' => 'Open Home Map',
        'public.economic-performance' => 'Explore Cagayan Economy',
        'public.businesses.index' => 'Browse Businesses Directory',
        'public.wishes.index' => 'Share a Business Wish',
        'public.sources' => 'Open About the Data',
    ];

    public function __construct(
        private readonly AskNumberCheck $numbers,
        private readonly PesoFormat $pesos,
    ) {}

    /**
     * @param  list<array{title: string, text: string, page: ?string, source_url: ?string, topic?: string}>  $usedEntries
     * @param  list<AskTable>  $tables
     * @return array{sources: list<AskSource>, links: list<AskSource>}
     */
    public function resolve(
        array $usedEntries,
        ?AskFinanceContext $finance,
        ?AskBusinessCounts $counts,
        ?AskWishes $wishes,
        string $answer,
        array $tables,
    ): array {
        $max = (int) config('cagayan.ask.sources_max');
        $sources = [];
        $links = [];

        // 1. Official verified external sources (e.g. DTI, BIR, SEC) are true sources.
        foreach ($usedEntries as $entry) {
            if (filled($entry['source_url'] ?? null)) {
                $url = (string) $entry['source_url'];
                $sources[$url] ??= new AskSource($entry['title'], $url);
            }
        }

        // 2. COA report PDFs behind quoted or tabled government figures.
        $shown = collect($tables)->flatMap(fn (AskTable $table): array => array_map(fn ($row): string => $row->label, $table->rows))->all();
        $reports = [];

        foreach ($finance === null ? [] : $finance->rows as $row) {
            if ($row->sourceUrl !== null && ($this->quotes($row, $answer) || in_array($row->town, $shown, true) || in_array($row->line, $shown, true))) {
                $reports[$row->sourceUrl] ??= new AskSource("{$row->town} FY{$row->fiscalYear} COA Report", $row->sourceUrl);
            }
        }

        if (count($sources) + count($reports) > $max) {
            $reports = [
                route('public.economic-performance', absolute: false) => new AskSource(
                    __('COA Sources on the Economy Page'),
                    route('public.economic-performance', absolute: false),
                ),
            ];
        }

        $sources = [...$sources, ...$reports];

        // 3. System dataset provenance when business counts/trends or public wishes back the answer.
        if ($counts !== null && ($counts->rows !== [] || $counts->series !== [])) {
            $url = $counts->series !== []
                ? route('public.economic-performance', absolute: false)
                : route('public.businesses.index', absolute: false);
            $label = $counts->series !== []
                ? __('Business Activity on Economy (Simulated Data)')
                : __('Businesses Directory (Simulated Data)');

            if (! $counts->simulated) {
                $label = $counts->series !== [] ? __('Business Activity on Economy') : __('Businesses Directory');
            }

            $sources[$url] ??= new AskSource($label, $url);
        }

        if ($wishes !== null && $wishes->items !== []) {
            $wishUrl = route('home', absolute: false).'#wish-cloud';
            $sources[$wishUrl] ??= new AskSource(__('Business Wish Word Cloud (Sample Data)'), $wishUrl);
            $links[$wishUrl] = new AskSource(__('See Word Cloud on Home'), $wishUrl);
        }

        // 4. Honest navigation links for helpful pages (never disguised as document citations).
        if ($counts !== null && $counts->series !== []) {
            $econUrl = route('public.economic-performance', absolute: false);
            $links[$econUrl] ??= new AskSource(__('Explore Business Trends on Economy'), $econUrl);
        }

        foreach ($usedEntries as $entry) {
            $page = $entry['page'] ?? null;

            if ($page === null || filled($entry['source_url'] ?? null)) {
                continue;
            }

            // Offer a clean page link only for site-usage guides or explicit Word Cloud/Businesses references.
            if (($entry['topic'] ?? '') !== 'using-kita') {
                continue;
            }

            if ($entry['title'] === 'Business Wish Word Cloud') {
                $url = route('home', absolute: false).'#wish-cloud';
                $links[$url] ??= new AskSource(__('See Word Cloud on Home'), $url);

                continue;
            }

            if (isset(self::PAGE_LINK_LABELS[$page])) {
                $url = route($page, absolute: false);
                $links[$url] ??= new AskSource(__(self::PAGE_LINK_LABELS[$page]), $url);
            }
        }

        return [
            'sources' => array_slice(array_values($sources), 0, $max),
            'links' => array_slice(array_values($links), 0, 3),
        ];
    }

    /** A row counts as quoted when the answer repeats its amount in any form, or names its town and its fiscal year. */
    private function quotes(AskFigureRow $row, string $answer): bool
    {
        $written = array_map(fn (array $number): float => $number['value'], $this->numbers->numbers($answer));

        foreach ([$this->pesos->words($row->value), $this->pesos->exact($row->value)] as $form) {
            foreach ($this->numbers->numbers($form) as $number) {
                foreach ($written as $value) {
                    if (abs($value - $number['value']) <= $number['tolerance']) {
                        return true;
                    }
                }
            }
        }

        $plainAnswer = ' '.Str::lower(Str::ascii($answer)).' ';
        $town = Str::lower(Str::ascii((string) preg_replace('/ City$/', '', $row->town)));

        return str_contains($plainAnswer, $town) && str_contains($plainAnswer, (string) $row->fiscalYear);
    }
}
