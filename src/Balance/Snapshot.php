<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

use Utopia\Pay\Balance\Snapshot\Debt;
use Utopia\Pay\Balance\Snapshot\Holding;

final readonly class Snapshot
{
    /** @var array<string, Holding> */
    public array $holdings;

    /** @var array<string, Debt> */
    public array $debts;

    /** @var array<string, int> */
    public array $booked;

    /**
     * @param array<string, Holding> $holdings
     * @param array<string, Debt> $debts
     * @param array<string, int> $booked
     */
    public function __construct(
        public string $unit,
        array $holdings = [],
        array $debts = [],
        public ?\DateTimeImmutable $expiredThrough = null,
        public ?\DateTimeImmutable $drawnThrough = null,
        array $booked = [],
    ) {
        if ($unit === '') {
            throw new \InvalidArgumentException('A snapshot needs a unit');
        }
        \ksort($holdings, \SORT_STRING);
        $this->holdings = $holdings;
        $this->debts = self::ordered($debts);
        foreach ($booked as $stream => $micros) {
            if ($micros < 0) {
                throw new \InvalidArgumentException("Stream {$stream} cannot be booked below zero");
            }
        }
        \ksort($booked, \SORT_STRING);
        $this->booked = $booked;
    }

    public function apply(Changes $changes): self
    {
        if ($changes->unit !== $this->unit) {
            throw new \InvalidArgumentException("This snapshot counts {$this->unit}, not {$changes->unit}");
        }
        $debts = $this->debts;
        foreach ($changes->debts as $debit => $debt) {
            if ($debt === null) {
                unset($debts[$debit]);
            } else {
                $debts[$debit] = $debt;
            }
        }

        return new self($this->unit, \array_replace($this->holdings, $changes->holdings), $debts, $changes->expiredThrough, $changes->drawnThrough, \array_replace($this->booked, $changes->booked));
    }

    /**
     * @param array<string, Debt> $debts
     * @return array<string, Debt>
     */
    public static function ordered(array $debts): array
    {
        $since = \array_map(static fn (Debt $debt): int => (int) $debt->since->format('Uv'), $debts);
        \uksort($debts, static fn (int|string $a, int|string $b): int => ($since[$a] <=> $since[$b]) ?: \strcmp((string) $a, (string) $b));

        return $debts;
    }
}
