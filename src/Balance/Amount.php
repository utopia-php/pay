<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

final readonly class Amount
{
    public function __construct(
        public int $micros,
        public string $unit,
    ) {
        if ($unit === '') {
            throw new \InvalidArgumentException('An amount needs a unit');
        }
    }

    public static function zero(string $unit): self
    {
        return new self(0, $unit);
    }

    public function plus(self $other): self
    {
        $this->assertSameUnit($other);
        if ($other->micros > 0 ? $this->micros > \PHP_INT_MAX - $other->micros : $this->micros < \PHP_INT_MIN - $other->micros) {
            throw new \OverflowException("{$this->micros} + {$other->micros} overflows");
        }

        return new self($this->micros + $other->micros, $this->unit);
    }

    public function minus(self $other): self
    {
        $this->assertSameUnit($other);
        if ($other->micros > 0 ? $this->micros < \PHP_INT_MIN + $other->micros : $this->micros > \PHP_INT_MAX + $other->micros) {
            throw new \OverflowException("{$this->micros} - {$other->micros} overflows");
        }

        return new self($this->micros - $other->micros, $this->unit);
    }

    public function negate(): self
    {
        if ($this->micros === \PHP_INT_MIN) {
            throw new \OverflowException('The smallest amount has no negation');
        }

        return new self(-$this->micros, $this->unit);
    }

    public function min(self $other): self
    {
        $this->assertSameUnit($other);

        return $this->micros <= $other->micros ? $this : $other;
    }

    public function isZero(): bool
    {
        return $this->micros === 0;
    }

    public function isPositive(): bool
    {
        return $this->micros > 0;
    }

    public function isNegative(): bool
    {
        return $this->micros < 0;
    }

    private function assertSameUnit(self $other): void
    {
        if ($this->unit !== $other->unit) {
            throw new \InvalidArgumentException("Cannot combine {$this->unit} with {$other->unit}");
        }
    }
}
