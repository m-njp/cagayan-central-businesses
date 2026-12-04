<?php

namespace App\Data;

final readonly class PublicBusinessListingPage
{
    /** @param  list<PublicBusinessListing>  $rows */
    public function __construct(
        public array $rows,
        public int $perPage,
        public ?string $nextCursor,
    ) {}
}
