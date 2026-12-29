<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Balance;

use PHPUnit\Framework\TestCase;
use Utopia\Pay\Balance\Amount;
use Utopia\Pay\Balance\UnitPrice;

final class UnitPriceTest extends TestCase
{
    public function testMatchesExactHalfUpRoundingForEveryQuantityInRange(): void
    {
        foreach ([[150_000, 1_000_000], [1, 2], [7, 3], [2_800_000, 1_000_000_000], [1, 1]] as [$micros, $per]) {
            $price = new UnitPrice(new Amount($micros, 'USD'), $per);
            foreach ([0, 1, 2, 3, 4, 5, 10, 999, 1_000, 1_001, 3_333_333, 1_000_000, 2_500_001] as $quantity) {
                $this->assertSame(
                    \intdiv(2 * $quantity * $micros + $per, 2 * $per),
                    $price->of($quantity)->micros,
                    "{$quantity} at {$micros} per {$per}",
                );
            }
        }
    }

    public function testAQuantityWhoseNaiveProductOverflowsIsPricedExactly(): void
    {
        $perGigabyte = new UnitPrice(new Amount(150_000, 'USD'), 1_000_000_000);

        $petabyte = $perGigabyte->of(1_000_000_000_000_000);

        $this->assertSame(150_000_000_000, $petabyte->micros);
        $this->assertSame('USD', $petabyte->unit);
    }

    public function testStoragePricedPerByteHourAndYenPricesAreAccepted(): void
    {
        $perByteHour = new UnitPrice(new Amount(2_800_000, 'USD'), 100_000_000_000 * 720);
        $yen = new UnitPrice(new Amount(420_000_000, 'JPY'), 100_000_000_000);

        $this->assertSame(2_800_000, $perByteHour->of(100_000_000_000 * 720)->micros);
        $this->assertSame(1_400_000, $perByteHour->of(50_000_000_000 * 720)->micros);
        $this->assertSame(39, $perByteHour->of(1_000_000_000)->micros);
        $this->assertSame(420_000_000, $yen->of(100_000_000_000)->micros);
    }

    public function testRefusesAPriceThatCouldOverflowWhenApplied(): void
    {
        $this->expectException(\OverflowException::class);

        new UnitPrice(new Amount(\PHP_INT_MAX, 'USD'), 2);
    }

    public function testRefusesATotalThatOverflows(): void
    {
        $price = new UnitPrice(new Amount(\PHP_INT_MAX, 'USD'), 1);

        $this->assertSame(\PHP_INT_MAX, $price->of(1)->micros);
        $this->expectException(\OverflowException::class);
        $price->of(2);
    }
}
