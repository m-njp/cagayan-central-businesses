<?php

namespace App\Enums;

/** What a message to Ask Kita does: asks something, asks for the last answer in another form, or greets. */
enum AskAct: string
{
    case Question = 'question';
    case FormatChange = 'format_change';
    case Greeting = 'greeting';
}
