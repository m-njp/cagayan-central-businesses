<?php

namespace App\Enums;

/** How a verified figure was checked (D55): a person against the report, two COA reports agreeing, or only the automatic checks. */
enum FinanceVerification: string
{
    case Person = 'person';
    case Corroborated = 'corroborated';
    case Automatic = 'automatic';
}
