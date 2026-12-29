<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

final readonly class UnitPrice
{
    private int $micros;

    private int $quantity;

    public function __construct(
        public Amount $amount,
        public int $per,
    ) {
        if ($per < 1) {
            throw new \InvalidArgumentException("A price is per at least one unit, not {$per}");
        }
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException('A price cannot be negative');
        }

        $divisor = $this->gcd($amount->micros, $per);
        $this->micros = \intdiv($amount->micros, $divisor);
        $this->quantity = \intdiv($per, $divisor);
        if ($this->micros > \intdiv(\PHP_INT_MAX, $this->quantity)) {
            throw new \OverflowException("{$amount->micros} per {$per} could overflow when applied");
        }
    }

    public function of(int $quantity): Amount
    {
        if ($quantity < 0) {
            throw new \InvalidArgumentException("A quantity cannot be negative, got {$quantity}");
        }

        $blocks = \intdiv($quantity, $this->quantity);
        $rest = $quantity % $this->quantity;

        if ($blocks > 0 && $this->micros > \intdiv(\PHP_INT_MAX, $blocks)) {
            throw new \OverflowException("{$quantity} at {$this->amount->micros} per {$this->per} overflows");
        }
        $whole = $blocks * $this->micros;

        $partial = $rest * $this->micros;
        $rounded = \intdiv($partial, $this->quantity);
        $remainder = $partial % $this->quantity;
        if ($remainder >= $this->quantity - $remainder) {
            $rounded++;
        }

        return new Amount($whole, $this->amount->unit)->plus(new Amount($rounded, $this->amount->unit));
    }

    private function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return \max(1, $a);
    }
}
