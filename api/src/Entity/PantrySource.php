<?php

declare(strict_types=1);

namespace App\Entity;

enum PantrySource: string
{
    case User = 'user';
    case Ai = 'ai';
    case Purchase = 'purchase';
}
