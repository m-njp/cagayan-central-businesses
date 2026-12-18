<?php

namespace App\Data;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final readonly class Pagination
{
    public function __construct(
        public int $page, public int $lastPage, public int $total, public ?string $previous, public ?string $next,
    ) {}

    /** @param LengthAwarePaginator<int, mixed> $results */
    public static function from(LengthAwarePaginator $results): self
    {
        return new self(
            $results->currentPage(), $results->lastPage(), $results->total(), $results->previousPageUrl(), $results->nextPageUrl(),
        );
    }
}
