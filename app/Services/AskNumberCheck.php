<?php

namespace App\Services;

use App\Data\AskVerificationFacts;

/**
 * Checks the numbers in a model answer against the numbers it was given (D52: the model may do basic math, the server
 * verifies it). When structured AskVerificationFacts are supplied, multi-year totals, averages and counts are checked
 * directly against the true ordered SQL series rather than regex slices across interleaved change/rank text.
 */
final class AskNumberCheck
{
    // Filipino answers write milyon and bilyon.
    private const array SCALES = ['thousand' => 1e3, 'k' => 1e3, 'million' => 1e6, 'milyon' => 1e6, 'm' => 1e6, 'billion' => 1e9, 'bilyon' => 1e9, 'b' => 1e9];

    private const string NUMBER = '/(?<![\p{L}\d.,])(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d+))?(?:\s?(%|thousand|million|milyon|billion|bilyon|[KMB])(?![\p{L}]))?/iu';

    public function passes(string $answer, string $given, ?AskVerificationFacts $facts = null): bool
    {
        return $this->unverified($answer, $given, $facts) === null;
    }

    /** The first number in the answer that the given text and structured facts do not support, or null when all pass. */
    public function unverified(string $answer, string $given, ?AskVerificationFacts $facts = null): ?string
    {
        $operands = array_values(array_filter($this->numbers($given), fn (array $number): bool => ! $this->exempt($number)));

        if ($facts !== null) {
            foreach ($facts->amounts as $value) {
                $operands[] = ['text' => (string) $value, 'value' => $value, 'tolerance' => 0.01, 'percent' => false, 'integer' => false];
            }

            foreach ($facts->percents as $value) {
                $operands[] = ['text' => "{$value}%", 'value' => $value, 'tolerance' => 0.06, 'percent' => true, 'integer' => false];
            }
        }

        $written = array_values(array_filter($this->numbers($answer), fn (array $number): bool => ! $this->exempt($number)));

        // Given numbers the answer states itself: the only first operands a worked-out number may use.
        $anchors = array_values(array_filter($operands, fn (array $operand): bool => $this->any(
            $written,
            fn (array $number): bool => $number['percent'] === $operand['percent'] && abs($number['value'] - $operand['value']) <= $number['tolerance'],
        )));

        foreach ($written as $number) {
            if (! $this->derivable($number, $operands, $anchors, $facts)) {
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
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $number
     * @param  list<array{text: string, value: float, tolerance: float, percent: bool, integer: bool}>  $operands
     * @param  list<array{text: string, value: float, tolerance: float, percent: bool, integer: bool}>  $anchors
     */
    private function derivable(array $number, array $operands, array $anchors, ?AskVerificationFacts $facts): bool
    {
        // Verified integer counts (e.g. 29 reporting towns, 12 towns with surplus, 18 wishes) pass directly.
        if ($facts !== null && $number['integer'] && in_array((int) round($number['value']), $facts->validCounts, true)) {
            return true;
        }

        $target = abs($number['value']);
        $byPercent = fn (array $list, bool $percent): array => array_values(array_filter($list, fn (array $operand): bool => $operand['percent'] === $percent));
        [$percents, $amounts] = [$byPercent($operands, true), $byPercent($operands, false)];

        if ($this->any($number['percent'] ? $percents : $amounts, fn (array $operand): bool => abs(abs($operand['value']) - $target) <= $number['tolerance'])) {
            return true;
        }

        $ratio = fn (float $a, float $b): ?float => abs($b) < 1e-9 ? null : $a / $b;
        $operations = $number['percent']
            ? [
                [$byPercent($anchors, true), $percents, [fn (float $a, float $b): float => $a - $b]],
                [$byPercent($anchors, false), $amounts, [
                    fn (float $a, float $b): ?float => $ratio(($a - $b) * 100, abs($b)),
                    fn (float $a, float $b): ?float => $ratio(($b - $a) * 100, abs($a)),
                    fn (float $a, float $b): ?float => $ratio($a * 100, $b),
                    fn (float $a, float $b): ?float => $ratio($b * 100, $a),
                ]],
            ]
            : [[$byPercent($anchors, false), $amounts, [
                fn (float $a, float $b): float => $a - $b,
                fn (float $a, float $b): float => $a + $b,
                fn (float $a, float $b): float => ($a + $b) / 2,
                fn (float $a, float $b): ?float => $ratio($a, $b),
                fn (float $a, float $b): ?float => $ratio($b, $a),
            ]]];

        foreach ($operations as [$firsts, $seconds, $functions]) {
            foreach ($firsts as $first) {
                foreach ($seconds as $second) {
                    if ($first['value'] !== $second['value'] && $this->any($functions, fn (callable $function): bool => $this->reaches($function, $first, $second, $number))) {
                        return true;
                    }
                }
            }
        }

        // Sums and averages of an ordered multi-year series are checked against the SQL facts first.
        if (! $number['percent'] && $facts !== null) {
            foreach ($facts->series as $sequence) {
                $len = count($sequence);

                for ($start = 0; $start < $len; $start++) {
                    $sum = 0.0;

                    for ($end = $start; $end < $len; $end++) {
                        $sum += $sequence[$end];
                        $count = $end - $start + 1;

                        if ($count >= 2 && (abs(abs($sum) - $target) <= $number['tolerance'] + 0.05 || abs(abs($sum / $count) - $target) <= $number['tolerance'] + 0.05)) {
                            return true;
                        }
                    }
                }
            }
        }

        // Without structured facts, any contiguous run of the given amounts may make the sum or average.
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
     * @param  callable(float, float): ?float  $function
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $first
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $second
     * @param  array{text: string, value: float, tolerance: float, percent: bool, integer: bool}  $number
     */
    private function reaches(callable $function, array $first, array $second, array $number): bool
    {
        $results = [];

        foreach ([-1, 1] as $firstSide) {
            foreach ([-1, 1] as $secondSide) {
                $result = $function($first['value'] + $firstSide * $first['tolerance'], $second['value'] + $secondSide * $second['tolerance']);

                if ($result === null) {
                    return false;
                }

                $results[] = $result;
            }
        }

        $low = min($results) <= 0.0 && max($results) >= 0.0 ? 0.0 : min(array_map(abs(...), $results));
        $high = max(array_map(abs(...), $results));

        return abs($number['value']) >= $low - $number['tolerance'] && abs($number['value']) <= $high + $number['tolerance'];
    }

    /**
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
