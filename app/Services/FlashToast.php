<?php

namespace App\Services;

use Illuminate\Support\Str;
use Inertia\Inertia;

final class FlashToast
{
    /** @param array{type: 'success'|'info'|'warning'|'error', message: string} $toast */
    public static function send(array $toast): void
    {
        Inertia::flash('toast', ['id' => (string) Str::uuid(), ...$toast]);
    }
}
