<?php

declare(strict_types=1);

namespace App\Entity;

enum PantryKind: string
{
    case Staple = 'staple';
    case Leftover = 'leftover';
}
