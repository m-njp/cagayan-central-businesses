<?php

namespace App\Enums;

/** What a question asks for, read without the model; it picks the answer shape and the fixed replies (plan 26-12-06). */
enum AskQuestionKind: string
{
    case Figures = 'figures';
    case Trend = 'trend';
    case Compare = 'compare';
    case Business = 'business';
    case Wishes = 'wishes';
    case Glossary = 'glossary';
    case StartBusiness = 'start-business';
    case Greeting = 'greeting';
    case Talk = 'talk';
    case General = 'general';
}
