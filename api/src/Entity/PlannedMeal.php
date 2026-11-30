<?php

declare(strict_types=1);

namespace App\Entity;

/** Moment du repas d'une recette de la session (spec 13). */
enum PlannedMeal: string
{
    case Lunch = 'lunch';
    case Dinner = 'dinner';
}
