<?php

namespace App\Services;

use App\Data\AskBusinessQuestion;
use App\Data\AskFigureQuestion;
use App\Data\AskReading;
use App\Enums\AskAct;
use App\Enums\AskTopic;
use App\Models\Municipality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads structured hints from an Ask Kita question (towns, finance lines, Business Categories, years, format cues,
 * analytical modifiers). Used for fast-path checks, tool argument validation, and the deterministic 1-call fallback
 * when tool calling is off or rejected by the provider.
 */
final class AskFigureIntent
{
    public function __construct(
        private readonly FinanceYears $financeYears,
        private readonly AskKnowledge $knowledge,
    ) {}

    public function reading(string $question, ?AskFigureQuestion $previousFigures = null, ?AskBusinessQuestion $previousBusiness = null): AskReading
    {
        $text = ' '.$this->normalize($question).' ';
        $parts = $this->parts($question);
        $hasPrevious = $previousFigures !== null || $previousBusiness !== null;
        $follows = $hasPrevious && $this->continues($question);
        $compare = $this->mentions($text, config('cagayan.ask.compare_words'));
        $towns = $parts['towns'];

        if ($follows && $compare && $towns !== [] && $previousFigures !== null) {
            $towns = array_values(array_unique([...$previousFigures->townIds, ...$towns]));
        }

        $categories = $this->categoryIds($question);
        $startBusiness = $this->mentions($text, config('cagayan.ask.start_business_words'));
        $wishes = $this->mentions($text, config('cagayan.ask.wish_words'));
        $terms = $this->glossaryTerms($question);
        $format = $this->format($question);
        $byIndustry = $this->mentions($text, config('cagayan.ask.industry_words'));
        $businessTrends = $this->mentions($text, config('cagayan.ask.trend_words'));
        $heading = $this->mentions($text, config('cagayan.ask.heading_words'));
        $bottom = $this->mentions($text, config('cagayan.ask.bottom_words'));
        $growth = $this->mentions($text, config('cagayan.ask.growth_words'));
        $deficit = $this->mentions($text, config('cagayan.ask.deficit_words'));
        $ranking = $this->mentions($text, config('cagayan.ask.ranking_words')) || ($follows && $parts['province'] && $towns === [] && $compare) || ($deficit && $towns === []);
        // A trend or where-is-it-heading question about one town reads every year; a ranking or a named year keeps its own span.
        $allYears = $this->mentions($text, config('cagayan.ask.all_years_words'))
            || (($businessTrends || $heading) && ! $ranking && $parts['years'] === []);
        $asksDefinition = preg_match('/^\s*(what\s+(is|are|does)|ano\s+ang|define|meaning\s+of)\b/i', $question) === 1;
        $asksHowTo = preg_match('/^\s*(how\s+(do|can|to)|where\s+(can|do)|can\s+i|is\s+my|paano|saan)\b/i', $question) === 1;
        $asksBusinessData = ($categories !== [] || $byIndustry || $this->mentions($text, config('cagayan.ask.business_words')))
            && ($this->mentions($text, config('cagayan.ask.business_data_words')) || $towns !== [] || $parts['province'] || $parts['ranking'] || $businessTrends)
            && ! $asksDefinition
            && ! $asksHowTo;
        $topic = match (true) {
            $wishes && $parts['lines'] === [] => AskTopic::Wishes,
            $startBusiness => AskTopic::StartBusiness,
            $parts['lines'] === [] && $this->mentions($text, config('cagayan.ask.non_figure_words')) => AskTopic::UsingKita,
            $parts['lines'] === [] && $asksDefinition && $terms !== [] => AskTopic::Glossary,
            $parts['lines'] === [] && $asksHowTo => AskTopic::UsingKita,
            $parts['lines'] === [] && $asksBusinessData => AskTopic::Businesses,
            $parts['lines'] !== [] || $towns !== [] || $parts['province'] => AskTopic::Finances,
            $terms !== [] => AskTopic::Glossary,
            default => AskTopic::Other,
        };
        // A message with no subject of its own that asks to see something reads the one being discussed.
        $follows = $follows || ($hasPrevious && $topic === AskTopic::Other && $this->mentions($text, config('cagayan.ask.show_words')));

        return new AskReading(
            act: match (true) {
                preg_match(config('cagayan.ask.greeting_pattern'), $question) === 1 => AskAct::Greeting,
                $hasPrevious && $this->formatOnly($question) => AskAct::FormatChange,
                default => AskAct::Question,
            },
            topic: $topic,
            townIds: $towns,
            lineCodes: $parts['lines'],
            categoryIds: $categories,
            years: $parts['years'],
            terms: $terms,
            province: $parts['province'],
            ranking: $ranking,
            followsPrevious: $follows,
            table: $format['table'],
            exact: $format['exact'],
            expound: $format['expound'],
            allYears: $allYears,
            bottom: $bottom,
            growth: $growth,
            deficit: $deficit,
            businessTrends: $businessTrends,
            byIndustry: $byIndustry,
            wishes: $wishes,
            list: $this->mentions($text, config('cagayan.ask.list_words')),
            heading: $heading,
        );
    }

    /**
     * The towns, lines, years and analytical modifiers a reading asks for, or null when it asks for no figures.
     */
    public function figures(AskReading $reading, ?AskFigureQuestion $previous = null): ?AskFigureQuestion
    {
        $sortBy = $reading->growth ? 'percent_change' : 'value';
        $sortDirection = $reading->bottom ? 'asc' : 'desc';
        $filter = $reading->deficit && $reading->townIds === [] ? 'deficit' : 'all';

        if ($previous !== null) {
            $towns = match (true) {
                $reading->townIds !== [] => $reading->townIds,
                $reading->province => [],
                default => $previous->townIds,
            };
            $lines = $reading->lineCodes ?: $previous->lineCodes;
            $ranking = ($reading->ranking && $lines !== []) || ($reading->townIds === [] && $previous->ranking);

            if ($towns === [] && ! $ranking && ! $reading->province) {
                return null;
            }

            $years = $reading->allYears
                ? [$this->financeYears->publishedFirstYear(), $this->financeYears->publishedLastYear()]
                : ($reading->years !== [] ? $reading->years : [$previous->fromYear, $previous->toYear]);

            return $this->build(
                $towns,
                $lines,
                $years,
                $ranking,
                $reading->years === [] && ! $reading->allYears ? $previous->namedSpan : null,
                $reading->growth ? $sortBy : $previous->sortBy,
                $reading->bottom ? 'asc' : ($reading->ranking ? 'desc' : $previous->sortDirection),
                $reading->deficit ? $filter : $previous->filter,
                $reading->allYears || $previous->allYears,
            );
        }

        $ranking = $reading->ranking && ($reading->lineCodes !== [] || $reading->deficit);

        if ($reading->townIds === [] && ! $reading->province && ! $ranking) {
            return null;
        }

        if ($reading->lineCodes === [] && $reading->topic !== AskTopic::Finances) {
            return null;
        }

        $lines = $reading->lineCodes !== []
            ? $reading->lineCodes
            : ($reading->deficit ? ['performance.surplus'] : config('cagayan.ask.figure_default_lines'));

        $years = $reading->allYears
            ? [$this->financeYears->publishedFirstYear(), $this->financeYears->publishedLastYear()]
            : $reading->years;

        return $this->build($reading->townIds, $lines, $years, $ranking, null, $sortBy, $sortDirection, $filter, $reading->allYears);
    }

    public function read(string $question): ?AskFigureQuestion
    {
        return $this->figures($this->reading($question));
    }

    public function follow(string $question, AskFigureQuestion $previous): ?AskFigureQuestion
    {
        return $this->figures($this->reading($question, $previous), $previous);
    }

    /**
     * Whether a question leans on the previous turn. Standalone brand/definition questions ("What is Kita?",
     * "Why is it called Kita?") do not inherit previous figures.
     */
    public function continues(string $question): bool
    {
        $text = ' '.$this->normalize($question).' ';

        if (str_contains($text, ' kita ') || str_contains($text, ' project kita ')) {
            return false;
        }

        $parts = $this->parts($question);

        return $parts['towns'] !== []
            || $parts['lines'] !== []
            || $parts['years'] !== []
            || $parts['province']
            || $parts['ranking']
            || $this->mentions($text, config('cagayan.ask.follow_up_words'))
            || $this->formatOnly($question);
    }

    /** @return array{table: bool, exact: bool, expound: bool} */
    public function format(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';

        return [
            'table' => $this->mentions($text, config('cagayan.ask.table_words')),
            'exact' => $this->mentions($text, config('cagayan.ask.exact_words')),
            'expound' => $this->mentions($text, config('cagayan.ask.expound_words')),
        ];
    }

    public function formatOnly(string $question): bool
    {
        $text = ' '.$this->normalize($question).' ';
        $format = $this->format($question);

        if (! $format['table'] && ! $format['exact']) {
            return false;
        }

        foreach ([...config('cagayan.ask.table_words'), ...config('cagayan.ask.exact_words'), ...config('cagayan.ask.format_filler_words')] as $word) {
            $text = str_replace(' '.$this->normalize($word).' ', ' ', $text);
        }

        return trim($text) === '';
    }

    /**
     * @param  list<int>  $years
     * @return list<int>
     */
    public function unpublishedYears(array $years): array
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();

        return array_values(array_unique(array_filter($years, fn (int $year): bool => $year < $first || $year > $last)));
    }

    /** @return array<int, string> */
    public function townNames(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';
        $names = [];

        foreach ($this->allTowns() as $id => $name) {
            foreach ($this->spellings($name) as $spelling) {
                if (str_contains($text, " {$spelling} ")) {
                    $names[$id] = $name;

                    break;
                }
            }
        }

        return $names;
    }

    /**
     * Resolve explicit municipality name strings (e.g. from LLM tool arguments) to valid municipality IDs.
     *
     * @param  list<string>  $names
     * @return list<int>
     */
    public function resolveTownIds(array $names): array
    {
        $ids = [];

        foreach ($names as $raw) {
            foreach (array_keys($this->townNames($raw)) as $id) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Resolve explicit Business Category name strings (or codes) to valid category IDs.
     *
     * @param  list<string>  $names
     * @return list<int>
     */
    public function resolveCategoryIds(array $names): array
    {
        $all = once(fn (): array => DB::table('business_categories')->get(['id', 'code', 'name'])->all());
        $ids = [];

        foreach ($names as $raw) {
            $needle = $this->normalize($raw);

            if ($needle === '') {
                continue;
            }

            foreach ($all as $category) {
                $normName = $this->normalize((string) $category->name);
                $normCode = $this->normalize((string) $category->code);

                if ($needle === $normName || $needle === $normCode || str_contains($normName, $needle) || str_contains($needle, $normName)) {
                    $ids[] = (int) $category->id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Validate and resolve finance line codes or labels from tool arguments against displayed finance_lines.
     *
     * @param  list<string>  $inputs
     * @return list<string>
     */
    public function resolveLineCodes(array $inputs): array
    {
        $valid = once(fn (): array => DB::table('finance_lines')->where('displayed', true)->pluck('label', 'code')->all());
        $codes = [];

        foreach ($inputs as $raw) {
            $trimmed = trim($raw);

            if (isset($valid[$trimmed])) {
                $codes[] = $trimmed;

                continue;
            }

            foreach ($this->lines(' '.$this->normalize($trimmed).' ') as $matched) {
                if (isset($valid[$matched])) {
                    $codes[] = $matched;
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /**
     * @param  list<int>  $towns
     * @param  list<string>  $lines
     * @param  list<int>  $years
     */
    private function build(
        array $towns,
        array $lines,
        array $years,
        bool $ranking,
        ?bool $namedSpan = null,
        string $sortBy = 'value',
        string $sortDirection = 'desc',
        string $filter = 'all',
        bool $allYears = false,
    ): AskFigureQuestion {
        [$fromYear, $toYear, $span] = $this->years($years, $ranking);

        return new AskFigureQuestion(
            townIds: $towns,
            lineCodes: $lines,
            fromYear: $fromYear,
            toYear: $toYear,
            namedSpan: $namedSpan ?? $span,
            ranking: $ranking,
            sortBy: $sortBy,
            sortDirection: $sortDirection,
            filter: $filter,
            allYears: $allYears,
        );
    }

    /** @return array{towns: list<int>, lines: list<string>, years: list<int>, province: bool, ranking: bool} */
    private function parts(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';
        $lines = $this->lines($text);
        preg_match_all('/(?<!\d)((?:19|20)\d\d)(?!\d)/', $text, $matches);

        return [
            'towns' => array_keys($this->townNames($question)),
            'lines' => $lines,
            'years' => array_values(array_unique(array_map('intval', $matches[1]))),
            'province' => $this->mentions($text, config('cagayan.ask.province_words')),
            'ranking' => $lines !== [] && $this->mentions($text, config('cagayan.ask.ranking_words')),
        ];
    }

    /** @return list<int> */
    private function categoryIds(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';
        $names = once(fn (): array => DB::table('business_categories')->pluck('name', 'id')->all());

        return array_keys(array_filter($names, fn (string $name): bool => str_contains($text, ' '.$this->normalize($name).' ')));
    }

    /** @return list<string> */
    private function glossaryTerms(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';
        $titles = [];

        foreach (once(fn (): array => $this->knowledge->glossary()) as $term) {
            foreach ($term['aliases'] as $alias) {
                if (str_contains($text, ' '.$this->normalize($alias).' ')) {
                    $titles[] = $term['entry']->title;

                    break;
                }
            }
        }

        return $titles;
    }

    /** @return array<int, string> */
    private function allTowns(): array
    {
        return once(fn (): array => Municipality::query()->orderBy('id')->pluck('name', 'id')->all());
    }

    /** @return list<string> */
    private function spellings(string $name): array
    {
        $plain = $this->normalize($name);
        $spellings = [$plain, (string) preg_replace('/ city$/', '', $plain), str_replace(' ', '', $plain)];
        $spellings[] = (string) preg_replace(['/^santo /', '/^santa /'], ['sto ', 'sta '], $plain);

        return array_values(array_unique(array_filter($spellings, fn (string $spelling): bool => strlen($spelling) > 2)));
    }

    /** @return list<string> */
    private function lines(string $text): array
    {
        $codes = [];

        foreach (config('cagayan.ask.figure_lines') as $code => $words) {
            foreach ($words as $word) {
                $phrase = ' '.$this->normalize($word).' ';

                if (str_contains($text, $phrase)) {
                    $codes[] = $code;
                    $text = str_replace($phrase, ' ', $text);
                }
            }
        }

        return array_values(array_unique($codes));
    }

    /** @param  list<string>  $words */
    private function mentions(string $text, array $words): bool
    {
        foreach ($words as $word) {
            if (str_contains($text, ' '.$this->normalize($word).' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<int>  $named
     * @return array{int, int, bool}
     */
    private function years(array $named, bool $ranking): array
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();
        $named = array_values(array_unique(array_map(fn (int $year): int => max($first, min($last, $year)), $named)));
        sort($named);

        return match (count($named)) {
            0 => $ranking ? [$last, $last, false] : [max($first, $last - (int) config('cagayan.ask.default_years') + 1), $last, false],
            1 => [$named[0], $ranking ? $named[0] : min($last, $named[0] + (int) config('cagayan.ask.follow_years')), false],
            default => [$named[0], end($named), $named[0] !== end($named)],
        };
    }

    private function normalize(string $text): string
    {
        $ascii = Str::lower(Str::ascii($text));

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/', ' ', $ascii)));
    }
}
