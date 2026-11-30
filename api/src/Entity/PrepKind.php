<?php

declare(strict_types=1);

namespace App\Entity;

/** Nature d'une tâche à prévoir (spec 13). */
enum PrepKind: string
{
    case Thaw = 'thaw';
    case Marinate = 'marinate';
    case Soak = 'soak';
    case Rest = 'rest';
    case Prep = 'prep';
    case Other = 'other';
}
