<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance\Grant;

enum Source: string
{
    case Plan = 'plan';
    case Promotion = 'promotion';
    case Purchase = 'purchase';
    case AutoPurchase = 'auto_purchase';

    public function burnRank(): int
    {
        return match ($this) {
            self::Plan, self::Promotion => 0,
            self::Purchase, self::AutoPurchase => 1,
        };
    }
}
