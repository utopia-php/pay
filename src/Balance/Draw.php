<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

final readonly class Draw
{
    /** @param list<Entry> $entries */
    public function __construct(
        public array $entries,
        public Amount $shortfall,
        public bool $repeated,
    ) {
    }
}
