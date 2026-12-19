<?php

namespace App\Queries;

use App\Data\HomeOverview;

final class HomeOverviewQuery
{
    public function __construct(
        private TownAtlasQuery $atlas,
        private BarangayAtlasQuery $barangays,
        private FinanceMapQuery $finances,
        private SampleWishesQuery $wishes,
    ) {}

    public function get(): HomeOverview
    {
        return new HomeOverview(
            atlas: $this->atlas->get(),
            barangays: $this->barangays->get(),
            finances: $this->finances->get(),
            wishes: $this->wishes->get(),
        );
    }
}
