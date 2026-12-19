<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * One count per Philippine day of every Groq call Ask Kita makes, answers and transcriptions together, kept under
 * cagayan.ask.daily_cap so the box stops before the free Groq limit does.
 */
final class AskDailyCap
{
    /** @phpstan-impure */
    public function take(): bool
    {
        $key = 'ask:calls:'.now()->timezone(config('cagayan.display_timezone'))->toDateString();
        Cache::add($key, 0, now()->addDays(2));

        return (int) Cache::increment($key) <= (int) config('cagayan.ask.daily_cap');
    }
}
