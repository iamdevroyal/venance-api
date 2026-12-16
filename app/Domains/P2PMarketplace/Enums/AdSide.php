<?php

declare(strict_types=1);

namespace App\Domains\P2PMarketplace\Enums;

enum AdSide: string
{
    case Buy = 'buy';
    case Sell = 'sell';
}
