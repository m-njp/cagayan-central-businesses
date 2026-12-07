<?php

namespace App\Enums;

enum AskAnswerStatus: string
{
    case Answered = 'answered';
    case NotFound = 'not_found';
    case Clarify = 'clarify';
    case Refused = 'refused';
    case Busy = 'busy';
    case Off = 'off';
}
