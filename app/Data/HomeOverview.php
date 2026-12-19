<?php

namespace App\Data;

final readonly class HomeOverview
{
    /**
     * @param  list<BarangayProfile>  $barangays
     */
    public function __construct(
        public TownAtlas $atlas,
        public array $barangays,
        public FinanceMap $finances,
        public ?CommunityWishSnapshot $wishes,
    ) {}
}
