<?php

namespace App\Data;

/** One approved business in the public API, public-class fields only (P8, P15). */
final readonly class PublicBusinessListing
{
    /**
     * @param  array{code: string, name: string}  $category
     * @param  array{code: string, name: string}  $barangay
     * @param  array{code: string, name: string}  $town
     * @param  array{lng: float, lat: float}|null  $location  Storefronts only
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $type,
        public array $category,
        public array $barangay,
        public array $town,
        public int $yearEstablished,
        public bool $birRegistered,
        public string $permitStatus,
        public ?array $location,
    ) {}
}
