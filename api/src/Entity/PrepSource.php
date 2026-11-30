<?php

declare(strict_types=1);

namespace App\Entity;

/** auto : créée par le code depuis la recette ; ai : par l'assistant ; user : à la main dans l'app. */
enum PrepSource: string
{
    case Auto = 'auto';
    case Ai = 'ai';
    case User = 'user';
}
