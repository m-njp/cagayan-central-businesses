<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Peso amounts as Ask Kita writes them, from decimal strings with bcmath so no amount passes through a float. Prose uses
 * words ("₱1.33 billion"), a request for exact amounts the full figure ("₱1,328,465,373.12"), and a Net Income loss
 * reads in accounting parentheses wherever the Economy page shows one.
 */
final class PesoFormat
{
    private const array SCALES = [['1000000000', 'billion'], ['1000000', 'million']];

    /** ₱1.33 billion for 1,328,465,373.12, rounded half up to two decimals with trailing zeros dropped. */
    public function words(string $value): string
    {
        $size = $this->decimal(ltrim($value, '-'));

        foreach (self::SCALES as [$unit, $word]) {
            if (bccomp($size, $unit, 2) >= 0) {
                return $this->sign($value).'₱'.$this->trim(bcadd(bcdiv($size, $unit, 3), '0.005', 2))." {$word}";
            }
        }

        return $this->exact($value);
    }

    public function exact(string $value): string
    {
        [$whole, $cents] = array_pad(explode('.', $this->decimal(ltrim($value, '-'))), 2, '00');

        return $this->sign($value).'₱'.strrev(implode(',', str_split(strrev($whole), 3))).'.'.str_pad(substr($cents, 0, 2), 2, '0');
    }

    /** A loss in accounting parentheses, as the Executive Summary shows Net Income (design.md). */
    public function accounting(string $value, bool $exact = false): string
    {
        $text = $exact ? $this->exact(ltrim($value, '-')) : $this->words(ltrim($value, '-'));

        return str_starts_with($value, '-') ? "({$text})" : $text;
    }

    private function sign(string $value): string
    {
        return str_starts_with($value, '-') ? '-' : '';
    }

    private function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }

    /** @return numeric-string */
    public function decimal(string $value): string
    {
        // is_numeric also takes 1.2e9 and " 12", which bcmath refuses.
        if (! is_numeric($value) || preg_match('/^-?\d+(\.\d+)?$/', $value) !== 1) {
            throw new InvalidArgumentException('Peso amounts must be decimal strings.');
        }

        return $value;
    }
}
