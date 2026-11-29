<?php

declare(strict_types=1);

namespace App\Entity;

enum PantryStatus: string
{
    case Have = 'have';
    case Low = 'low';
    case Out = 'out';
}
