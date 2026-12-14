<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Utopia\Pay\Decline;
use Utopia\Pay\Decline\Reason;
use Utopia\Pay\Payment\Request;
use Utopia\Pay\Result;
use Utopia\Pay\Result\Status;

final class ResultTest extends TestCase
{
    public function testDeclinedResultCarriesItsDecline(): void
    {
        $result = new Result(Status::Declined, 'pi_1', 2500, 'usd', 'pm_1', new Decline(Reason::Hard, 'expired_card'));

        $this->assertSame(Reason::Hard, $result->decline?->reason);
    }

    /** @return iterable<string, array{Status, ?Decline}> */
    public static function mismatched(): iterable
    {
        yield 'declined without a decline' => [Status::Declined, null];
        yield 'paid with a decline' => [Status::Paid, new Decline(Reason::Soft)];
    }

    #[DataProvider('mismatched')]
    public function testDeclineIsPresentExactlyWhenDeclined(Status $status, ?Decline $decline): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Result($status, 'pi_1', decline: $decline);
    }

    public function testChargeRequestKeepsItsKey(): void
    {
        $request = new Request(2500, 'cus_1', 'pm_1', 'invoice:inv_1:attempt:0:method:pm_1', metadata: ['invoiceId' => 'inv_1']);

        $this->assertSame('invoice:inv_1:attempt:0:method:pm_1', $request->idempotencyKey);
        $this->assertFalse($request->customerPresent);
    }

    /** @return iterable<string, array{int, string}> */
    public static function invalidRequests(): iterable
    {
        yield 'no idempotency key' => [2500, ''];
        yield 'blank idempotency key' => [2500, ' '];
        yield 'zero amount' => [0, 'invoice:inv_1:attempt:0:method:pm_1'];
        yield 'negative amount' => [-1, 'invoice:inv_1:attempt:0:method:pm_1'];
    }

    #[DataProvider('invalidRequests')]
    public function testChargeRequestNeedsAPositiveAmountAndAKey(int $amount, string $idempotencyKey): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Request($amount, 'cus_1', 'pm_1', $idempotencyKey);
    }
}
