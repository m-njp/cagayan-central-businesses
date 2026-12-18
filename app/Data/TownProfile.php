<?php

namespace App\Data;

/** A town, or the whole province, on the map pickers. A null population reads "Not available", never 0. */
final readonly class TownProfile
{
    public function __construct(
        public string $code,
        public string $name,
        public string $kind,
        public ?TownFigure $population,
    ) {}
}
