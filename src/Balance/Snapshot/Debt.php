<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance\Snapshot;

final readonly class Debt
{
    public function __construct(
        public int $micros,
        public \DateTimeImmutable $since,
    ) {
        if ($micros <= 0) {
            throw new \InvalidArgumentException('An open debt owes a positive amount');
        }
    }

    public function equals(self $other): bool
    {
        return $this->micros === $other->micros && $this->since->format('U.u') === $other->since->format('U.u');
    }
}
