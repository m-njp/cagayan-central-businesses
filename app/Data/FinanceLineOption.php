<?php

namespace App\Data;

final readonly class FinanceLineOption
{
    public function __construct(public string $value, public string $label, public string $group, public string $groupLabel) {}
}
