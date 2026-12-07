<?php

namespace App\Enums;

/** What a question to Ask Kita is about (26-12-06), so a town named in a permit question reads no figures. */
enum AskTopic: string
{
    case Finances = 'finances';
    case Businesses = 'businesses';
    case Wishes = 'wishes';
    case Glossary = 'glossary';
    case StartBusiness = 'start_business';
    case UsingKita = 'using_kita';
    case Other = 'other';
}
