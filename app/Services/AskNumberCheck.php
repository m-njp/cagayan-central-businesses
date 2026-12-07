<?php

namespace App\Services;

/**
 * Checks the numbers in a model answer against the numbers it was given (owner decision 26-12-06: the model may do basic
 * math, the server verifies it). A number passes when it appears in the given text, or is the difference, sum, percent
 * change, ratio or average of two given numbers at least one of which the answer also states, or the sum or average of
 * a run of given numbers, to the precision the answer writes it. "₱1.33 billion", "₱1.33B" and "₱1,328,465,373.12" are
 * read as amounts, so either form matches. Years and small counts pass. Anything else means the answer is replaced by
 * the verified figures.
 *
 * The anchor rule exists because a context of thirty amounts holds hundreds of pairs: some pair of unrelated figures
 * nearly always differs by any round amount the model invents. Requiring one operand in the answer makes it show its work.
 *
 * Floats are fine here: this only compares written numbers within their own rounding, it never produces a figure.
 */
final class AskNumberCheck
{
    // Filipino answers write milyon and bilyon.
    private const array SCALES = ['thousand' => 1e3, 'k' => 1e3, 'million' => 1e6, 'milyon' => 1e6, 'm' => 1e6, 'billion' => 1e9, 'bilyon' => 1e9, 'b' => 1e9];

    private const string NUMBER = '/(?<![\p{L}\d.,])(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?(?:\s?(%|thousand|million|milyon|billion|bilyon|[KMB])(?![\p{L}]))?/iu';

    public function passes(string $answer, string $given): bool
    {
        return $this->unverified($answer, $given) === null;
    }

    /** The first number in the answer that the given text does not support, as written, or null when all pass. */
    public function unverified(string $answer, string $given): ?string
    {
        // Years and small counts are never operands, or 2024 ÷ 2023 would vouch for any percent.
        $operands = array_values(array_filter($this->numbers($given), fn (array $number): bool => ! $this->exempt($number)));
        $written = array_values(array_filter($this->numbers($answer), fn (array $number): bool => ! $this->exempt($number)));
        // Given numbers the answer states itself: the only first operands a worked-out number may use.
        $anchors = array_values(array_filter($operands, fn (array $operand): bool => $this->any(
            $written,
            fn (array $number): bool => $number['percent'] === $operand['percent'] && abs($number['value'] - $operand['value']) <= $number['tolerance'],
        )));

        foreach ($written as $number) {
            if (! $this->derivable($number, $operands, $anchors)) {
                return $number['text'];
            }
        }

        return null;
    }

    /** @return list<array{text: string, value: float, tolerance: float, percent: bool, integer: bool}> */
    public function numbers(string $text): array
    {
        preg_match_all(self::NUMBER, $text, $matches, PREG_SET_ORDER);

        return array_map(function (array $match): array {
            $suffix = strtolower($match[3] ?? '');
            $scale = self::SCALES[$suffix] ?? 1.0;
            $decimals = strlen($match[2] ?? '');

            return [
                'text' => $match[0],
                'value' => (float) (str_replace(',', '', $match[1]).($decimals > 0 ? ".{$match[2]}" : '')) * $scale,
                'tolerance' => 0.5 * 10 ** -$decimals * $scale + 1e-6,
                'percent' => $suffix === '%',
                'integer' => $decimals === 0 && $suffix === '',
            ];
        }, $matches);
    }

    /** @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $number */
    private function exempt(array $number): bool
    {
        $value = $number['value'];

        return $number['integer'] && ($value <= 10 || ($value >= 1990 && $value <= 2100));
    }

    /**
     * Amounts come from amounts (difference, sum, average, ratio); percents from percents or from two amounts (percent
     * change, share). Mixing the two would let a percent vouch for an amount.
     *
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $number
     * @param  list<array{text: string, value: float, tolerance: float, percent: bool, integer: bool}>  $operands
     * @param  list<array{text: string, value: float, tolerance: float, percent: bool, integer: bool}>  $anchors
     */
    private function derivable(array $number, array $operands, array $anchors): bool
    {
        $target = abs($number['value']);
        $of = fn (array $list, bool $percent): array => array_values(array_filter($list, fn (array $operand): bool => $operand['percent'] === $percent));
        [$percents, $amounts] = [$of($operands, true), $of($operands, false)];

        if ($this->any($number['percent'] ? $percents : $amounts, fn (array $operand): bool => abs(abs($operand['value']) - $target) <= $number['tolerance'])) {
            return true;
        }

        $ratio = fn (float $a, float $b): ?float => abs($b) < 1e-9 ? null : $a / $b;
        $operations = $number['percent']
            ? [
                [$of($anchors, true), $percents, [fn (float $a, float $b): float => $a - $b]],
                [$of($anchors, false), $amounts, [
                    fn (float $a, float $b): ?float => $ratio(($a - $b) * 100, abs($b)),
                    fn (float $a, float $b): ?float => $ratio(($b - $a) * 100, abs($a)),
                    fn (float $a, float $b): ?float => $ratio($a * 100, $b),
                    fn (float $a, float $b): ?float => $ratio($b * 100, $a),
                ]],
            ]
            : [[$of($anchors, false), $amounts, [
                fn (float $a, float $b): float => $a - $b,
                fn (float $a, float $b): float => $a + $b,
                fn (float $a, float $b): float => ($a + $b) / 2,
                fn (float $a, float $b): ?float => $ratio($a, $b),
                fn (float $a, float $b): ?float => $ratio($b, $a),
            ]]];

        foreach ($operations as [$firsts, $seconds, $functions]) {
            foreach ($firsts as $a) {
                foreach ($seconds as $b) {
                    if ($a['value'] !== $b['value'] && $this->any($functions, fn (callable $function): bool => $this->reaches($function, $a, $b, $number))) {
                        return true;
                    }
                }
            }
        }

        // Totals and averages over several years: runs of neighbouring amounts, as the context lists a line's years in order.
        $count = count($amounts);

        for ($start = 0; ! $number['percent'] && $start < $count; $start++) {
            [$sum, $slack] = [0.0, $number['tolerance']];

            for ($end = $start; $end < $count; $end++) {
                $sum += $amounts[$end]['value'];
                $slack += $amounts[$end]['tolerance'];
                $length = $end - $start + 1;

                if ($length >= 3 && (abs(abs($sum) - $target) <= $slack || abs(abs($sum / $length) - $target) <= $slack / $length + $number['tolerance'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the operation reaches the written number anywhere within the rounding of both operands, as "₱1.32 billion"
     * stands for anything from 1.315 to 1.325 billion: the operation is tried at the corners of that range.
     *
     * @param  callable(float, float): ?float  $function
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $a
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $b
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $number
     */
    private function reaches(callable $function, array $a, array $b, array $number): bool
    {
        $results = [];

        foreach ([-1, 1] as $aSide) {
            foreach ([-1, 1] as $bSide) {
                $result = $function($a['value'] + $aSide * $a['tolerance'], $b['value'] + $bSide * $b['tolerance']);

                if ($result === null) {
                    return false;
                }

                $results[] = $result;
            }
        }

        // Compared by size, as the answer writes "down ₱20 million" for a change of -20 million.
        $low = min($results) <= 0.0 && max($results) >= 0.0 ? 0.0 : min(array_map(abs(...), $results));
        $high = max(array_map(abs(...), $results));

        return abs($number['value']) >= $low - $number['tolerance'] && abs($number['value']) <= $high + $number['tolerance'];
    }

    /**
     * array_any() arrives in PHP 8.4; the project still runs on 8.3.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(T): bool  $test
     */
    private function any(array $items, callable $test): bool
    {
        foreach ($items as $item) {
            if ($test($item)) {
                return true;
            }
        }

        return false;
    }
}
