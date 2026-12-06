<?php

namespace App\Services;

use App\Data\AskFigureQuestion;
use App\Models\Municipality;
use Illuminate\Support\Str;

/**
 * Reads which towns, finance lines and fiscal years a question names, in plain PHP, so an answer needs one model
 * call and no tool round trip. A question gets figures only when it names a town or the province, or asks for a
 * ranking of a named line; "What is Kita?", "What is income?" or a permit question naming a town are answered from
 * the knowledge entries alone.
 */
final class AskFigureIntent
{
    public function __construct(private readonly FinanceYears $financeYears) {}

    public function read(string $question): ?AskFigureQuestion
    {
        $text = ' '.$this->normalize($question).' ';
        $townIds = $this->towns($text);
        $lineCodes = $this->lines($text);
        $province = $this->mentions($text, config('cagayan.ask.province_words'));
        $ranking = $lineCodes !== [] && $this->mentions($text, config('cagayan.ask.ranking_words'));

        if (($townIds === [] && ! $province && ! $ranking) || ($lineCodes === [] && $this->mentions($text, config('cagayan.ask.non_figure_words')))) {
            return null;
        }

        [$fromYear, $toYear, $namedSpan] = $this->years($text, $ranking);

        return new AskFigureQuestion(
            townIds: $townIds,
            lineCodes: $lineCodes === [] ? config('cagayan.ask.figure_default_lines') : $lineCodes,
            fromYear: $fromYear,
            toYear: $toYear,
            namedSpan: $namedSpan,
            ranking: $ranking,
        );
    }

    /**
     * Whether a question can lean on the previous one for its figures: it names a town, a line, the province, a
     * ranking or a year, or points back with a word such as "it" or "why". "What is Kita?" after a ranking does not.
     */
    public function continues(string $question): bool
    {
        $text = ' '.$this->normalize($question).' ';

        return $this->towns($text) !== []
            || $this->lines($text) !== []
            || preg_match('/(?<!\d)20\d\d(?!\d)/', $text) === 1
            || $this->mentions($text, config('cagayan.ask.province_words'))
            || $this->mentions($text, config('cagayan.ask.ranking_words'))
            || $this->mentions($text, config('cagayan.ask.follow_up_words'));
    }

    /** @return list<int> */
    private function towns(string $text): array
    {
        $ids = [];

        foreach (Municipality::query()->orderBy('id')->get(['id', 'name']) as $town) {
            foreach ($this->spellings($town->name) as $spelling) {
                if (str_contains($text, " {$spelling} ")) {
                    $ids[] = $town->id;

                    break;
                }
            }
        }

        return $ids;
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
     * @return array{int, int, bool}
     */
    private function years(string $text, bool $ranking): array
    {
        $first = $this->financeYears->publishedFirstYear();
        $last = $this->financeYears->publishedLastYear();
        preg_match_all('/(?<!\d)(20\d\d)(?!\d)/', $text, $matches);
        $named = array_values(array_unique(array_map(fn (string $year): int => max($first, min($last, (int) $year)), $matches[1])));
        sort($named);

        return match (count($named)) {
            0 => [max($first, $last - (int) config('cagayan.ask.default_years') + 1), $last, false],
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
