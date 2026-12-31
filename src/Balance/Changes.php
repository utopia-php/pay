<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

use Utopia\Pay\Balance\Snapshot\Debt;
use Utopia\Pay\Balance\Snapshot\Holding;

final readonly class Changes
{
    /**
     * @param list<Entry> $entries
     * @param array<string, int> $requested
     * @param array<string, Holding> $holdings
     * @param array<string, ?Debt> $debts
     * @param array<string, int> $booked
     */
    public function __construct(
        public string $unit,
        public array $entries,
        public array $requested,
        public array $holdings,
        public array $debts,
        public ?\DateTimeImmutable $expiredThrough,
        public ?\DateTimeImmutable $drawnThrough,
        public array $booked = [],
    ) {
    }
}
