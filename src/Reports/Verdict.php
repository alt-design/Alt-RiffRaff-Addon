<?php

declare(strict_types=1);

namespace AltDesign\RiffRaff\Reports;

enum Verdict: string
{
    case Spam = 'spam';
    case NotSpam = 'not_spam';
}
