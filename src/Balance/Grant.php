<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

use Utopia\Pay\Balance\Entry\Kind;
use Utopia\Pay\Balance\Grant\Source;

final readonly class Grant
{
    public function __construct(
        public string $id,
        public Source $source,
        public Amount $amount,
        public \DateTimeImmutable $grantedAt,
        public ?\DateTimeImmutable $expiresAt = null,
        public ?string $scope = null,
        public int $priority = 0,
        public ?string $cause = null,
    ) {
        if (\preg_match('/^[A-Za-z0-9._-]+$/', $id) !== 1 || Kind::tryFrom($id) !== null) {
            throw new \InvalidArgumentException("'{$id}' cannot be a grant id: use letters, digits, '.', '_' or '-', and not an entry kind");
        }
        if (!$amount->isPositive()) {
            throw new \InvalidArgumentException("Grant {$id} must be for a positive amount");
        }
        if ($expiresAt !== null && $expiresAt <= $grantedAt) {
            throw new \InvalidArgumentException("Grant {$id} expires before it is granted");
        }
    }

    public function isActiveAt(\DateTimeImmutable $at): bool
    {
        return $this->grantedAt <= $at && ($this->expiresAt === null || $at < $this->expiresAt);
    }

    public function covers(?string $product): bool
    {
        return $this->scope === null || $this->scope === $product;
    }

    public function hasSameTermsAs(self $other): bool
    {
        return $this->id === $other->id
            && $this->source === $other->source
            && $this->amount == $other->amount
            && $this->scope === $other->scope
            && $this->priority === $other->priority
            && $this->cause === $other->cause
            && $this->milliseconds($this->grantedAt) === $this->milliseconds($other->grantedAt)
            && $this->milliseconds($this->expiresAt) === $this->milliseconds($other->expiresAt);
    }

    private function milliseconds(?\DateTimeImmutable $at): ?string
    {
        return $at?->format('U.v');
    }
}
