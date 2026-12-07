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
 * Reads what an Ask Kita question asks for with word lists in plain PHP, so an answer needs one model call and no tool
 * round trip. reading() fills an AskReading; figures() turns it into the towns, lines and years to read: a question gets figures only when it names a town or the province, or asks for a
 * ranking of a named line, and a follow-up keeps what it does not change from the question before ("What about
 * Aparri?" keeps the line and years, "and 2023?" keeps the town and line).
 */
final class AskFigureIntent
{
    public function __construct(
        private readonly FinanceYears $financeYears,
        private readonly AskKnowledge $knowledge,
    ) {}

    /** A message read by the word lists, with the previous turn's figures for "compare with" and "what about". */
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
        $terms = $this->glossaryTerms($question);
        $format = $this->format($question);

        return new AskReading(
            act: match (true) {
                preg_match(config('cagayan.ask.greeting_pattern'), $question) === 1 => AskAct::Greeting,
                $hasPrevious && $this->formatOnly($question) => AskAct::FormatChange,
                default => AskAct::Question,
            },
            topic: match (true) {
                $startBusiness => AskTopic::StartBusiness,
                $parts['lines'] === [] && $this->mentions($text, config('cagayan.ask.non_figure_words')) => AskTopic::UsingKita,
                $parts['lines'] === [] && ($categories !== [] || $this->mentions($text, config('cagayan.ask.business_words'))) => AskTopic::Businesses,
                $parts['lines'] !== [] || $towns !== [] || $parts['province'] => AskTopic::Finances,
                $terms !== [] => AskTopic::Glossary,
                default => AskTopic::Other,
            },
            townIds: $towns,
            lineCodes: $parts['lines'],
            categoryIds: $categories,
            years: $parts['years'],
            terms: $terms,
            province: $parts['province'],
            // A province follow-up with "compare" ("compare with all towns") ranks the towns.
            ranking: $this->mentions($text, config('cagayan.ask.ranking_words')) || ($follows && $parts['province'] && $towns === [] && $compare),
            followsPrevious: $follows,
            table: $format['table'],
            exact: $format['exact'],
            expound: $format['expound'],
        );
    }

    /**
     * The towns, lines and years a reading asks for, or null when it asks for no figures. Pass the previous turn's
     * figures only when the reading follows them: what it names replaces the same part, the rest carries over.
     */
    public function figures(AskReading $reading, ?AskFigureQuestion $previous = null): ?AskFigureQuestion
    {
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

            $years = $reading->years !== [] ? $reading->years : [$previous->fromYear, $previous->toYear];

            return $this->build($towns, $lines, $years, $ranking, $reading->years === [] ? $previous->namedSpan : null);
        }

        $ranking = $reading->ranking && $reading->lineCodes !== [];

        if ($reading->townIds === [] && ! $reading->province && ! $ranking) {
            return null;
        }

        if ($reading->lineCodes === [] && $reading->topic !== AskTopic::Finances) {
            return null;
        }

        return $this->build($reading->townIds, $reading->lineCodes === [] ? config('cagayan.ask.figure_default_lines') : $reading->lineCodes, $reading->years, $ranking);
    }

    public function read(string $question): ?AskFigureQuestion
    {
        return $this->figures($this->reading($question));
    }

    /** The figures a follow-up asks for: what it names replaces the same part of the previous question, the rest carries over. */
    public function follow(string $question, AskFigureQuestion $previous): ?AskFigureQuestion
    {
        return $this->figures($this->reading($question, $previous), $previous);
    }

    /**
     * Whether a question can lean on the previous one: it names a town, a line, the province, a ranking or a year,
     * points back with a word such as "it" or "why", or only asks for another format. "What is Kita?" does not.
     */
    public function continues(string $question): bool
    {
        $text = ' '.$this->normalize($question).' ';
        $parts = $this->parts($question);

        return $parts['towns'] !== []
            || $parts['lines'] !== []
            || $parts['years'] !== []
            || $parts['province']
            || $parts['ranking']
            || $this->mentions($text, config('cagayan.ask.follow_up_words'))
            || $this->formatOnly($question);
    }

    /**
     * How the answer should look: a table, exact amounts, or a longer explanation. Words only; the data stays the same.
     *
     * @return array{table: bool, exact: bool, expound: bool}
     */
    public function format(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';

        return [
            'table' => $this->mentions($text, config('cagayan.ask.table_words')),
            'exact' => $this->mentions($text, config('cagayan.ask.exact_words')),
            'expound' => $this->mentions($text, config('cagayan.ask.expound_words')),
        ];
    }

    /** "Show it as a table" or "exact amounts please": only format words and filler, so the previous figures stay. */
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
     * Named years outside the published range, so the reply can say which years Kita has instead of quietly reading others.
     *
     * @param  list<int>  $years
     * @return list<int>
     */
    public function unpublishedYears(array $years): array
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();

        return array_values(array_unique(array_filter($years, fn (int $year): bool => $year < $first || $year > $last)));
    }

    /**
     * The towns a question names, with their names, for replies and suggestions.
     *
     * @return array<int, string>
     */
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

    public function mentionsAny(string $question, string $configKey): bool
    {
        return $this->mentions(' '.$this->normalize($question).' ', config($configKey));
    }

    /**
     * @param  list<int>  $towns
     * @param  list<string>  $lines
     * @param  list<int>  $years
     */
    private function build(array $towns, array $lines, array $years, bool $ranking, ?bool $namedSpan = null): AskFigureQuestion
    {
        [$fromYear, $toYear, $span] = $this->years($years, $ranking);

        return new AskFigureQuestion(
            townIds: $towns,
            lineCodes: $lines,
            fromYear: $fromYear,
            toYear: $toYear,
            namedSpan: $namedSpan ?? $span,
            ranking: $ranking,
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

    /**
     * Business Categories named in the question.
     *
     * @return list<int>
     */
    private function categoryIds(string $question): array
    {
        $text = ' '.$this->normalize($question).' ';
        $names = once(fn (): array => DB::table('business_categories')->pluck('name', 'id')->all());

        return array_keys(array_filter($names, fn (string $name): bool => str_contains($text, ' '.$this->normalize($name).' ')));
    }

    /**
     * Glossary entry titles whose name or other names the question uses.
     *
     * @return list<string>
     */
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

    /**
     * "Tuguegarao City" is also "Tuguegarao", "Santo Niño" also "Sto Nino", "Lal-Lo" also "Lallo".
     *
     * @return list<string>
     */
    private function spellings(string $name): array
    {
        $plain = $this->normalize($name);
        $spellings = [$plain, (string) preg_replace('/ city$/', '', $plain), str_replace(' ', '', $plain)];
        $spellings[] = (string) preg_replace(['/^santo /', '/^santa /'], ['sto ', 'sta '], $plain);

        return array_values(array_unique(array_filter($spellings, fn (string $spelling): bool => strlen($spelling) > 2)));
    }

    /**
     * Each named line once. "Net income" is read before "income", so it does not also ask for Income.
     *
     * @return list<string>
     */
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
     * Two or more named years read the span between the first and last. One named year reads it and the years
     * after it, except a ranking, which ranks that year. No named year reads the latest published years.
     *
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
