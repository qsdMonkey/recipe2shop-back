<?php

declare(strict_types=1);

namespace App\Entity;

enum ShoppingItemStatus: string
{
    case ToBuy = 'to_buy';
    case InCart = 'in_cart';
    case NotFound = 'not_found';
}
