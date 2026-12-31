<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance\Snapshot;

final readonly class Holding
{
    public function __construct(
        public int $remaining,
        public int $expired = 0,
        public int $voided = 0,
        public int $owed = 0,
    ) {
        if ($remaining < 0 || $expired < 0 || $voided < 0 || $owed < 0) {
            throw new \InvalidArgumentException('A grant cannot hold, expire, void or owe a negative amount');
        }
    }

    public function equals(self $other): bool
    {
        return $this->remaining === $other->remaining
            && $this->expired === $other->expired
            && $this->voided === $other->voided
            && $this->owed === $other->owed;
    }
}
