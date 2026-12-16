<?php

declare(strict_types=1);

namespace App\Entity;

/** Courses de la session (spec 14) : list = grosse course avec liste ; none = cuisiner avec ce qu'on a. */
enum ShoppingMode: string
{
    case List = 'list';
    case None = 'none';
}
