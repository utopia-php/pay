<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Balance;

use PHPUnit\Framework\TestCase;
use Utopia\Pay\Balance\Amount;
use Utopia\Pay\Balance\Draw;
use Utopia\Pay\Balance\Entry;
use Utopia\Pay\Balance\Entry\Kind;
use Utopia\Pay\Balance\Grant;
use Utopia\Pay\Balance\Grant\Source;
use Utopia\Pay\Balance\Ledger;

final class LedgerTest extends TestCase
{
    public function testAProductDrawsItsScopedGrantFirstThenSoonestExpiryThenPlanAndPromotionBeforePurchase(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 100, '2026-12-01'));
        $ledger->grant($this->grant('promotion', Source::Promotion, 100, '2026-12-02', expires: '2027-02-01'));
        $ledger->grant($this->grant('plan', Source::Plan, 100, '2026-12-03', expires: '2027-01-10'));
        $ledger->grant($this->grant('ai', Source::Purchase, 30, '2026-12-04', scope: 'ai'));
        $ledger->grant($this->grant('neverExpires', Source::Promotion, 20, '2026-12-05'));

        $ai = $ledger->draw('debit:team:ai', $this->usd(50), 'ai', $this->at('2026-12-20'));
        $storage = $ledger->draw('debit:team:storage', $this->usd(300), 'storage', $this->at('2026-12-20'));

        $this->assertSame([['ai', -30], ['plan', -20]], $this->moves($ai->entries));
        $this->assertSame([['plan', -80], ['promotion', -100], ['neverExpires', -20], ['purchase', -100]], $this->moves($storage->entries));
        $this->assertSame(0, $ai->shortfall->micros);
        $this->assertSame(0, $storage->shortfall->micros);
        $this->assertSame(0, $ledger->balance()->micros);
    }

    public function testAGrantNotYetGrantedOrAlreadyExpiredIsNotDrawn(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('expired', Source::Promotion, 50, '2026-11-01', expires: '2026-12-01'));
        $ledger->grant($this->grant('later', Source::Purchase, 50, '2026-12-31'));
        $ledger->grant($this->grant('current', Source::Purchase, 50, '2026-12-01'));

        $draw = $ledger->draw('debit:team:w1', $this->usd(70), 'storage', $this->at('2026-12-15'));

        $this->assertSame([['current', -50], [null, -20]], $this->moves($draw->entries));
        $this->assertSame(20, $draw->shortfall->micros);
        $this->assertSame(50, $ledger->remaining('expired')->micros);
        $this->assertSame(50, $ledger->remaining('later')->micros);
    }

    public function testWhatTheGrantsCannotCoverIsRecordedAsArrears(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('a', Source::Purchase, 5, '2026-12-01'));
        $ledger->grant($this->grant('b', Source::Purchase, 3, '2026-12-02'));

        $draw = $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));

        $this->assertSame([['a', -5], ['b', -3], [null, -2]], $this->moves($draw->entries));
        $this->assertSame(Kind::Arrears, $draw->entries[2]->kind);
        $this->assertSame('debit:team:w1:arrears', $draw->entries[2]->key);
        $this->assertSame(2, $draw->shortfall->micros);
        $this->assertSame(2, $ledger->arrears()->micros);
        $this->assertSame(-2, $ledger->balance()->micros);
    }

    public function testRepeatingADrawWritesNothingAndReportsTheFirstOutcome(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('a', Source::Purchase, 5, '2026-12-01'));

        $first = $ledger->draw('debit:team:w1', $this->usd(8), product: null, at: $this->at('2026-12-10'));

        $again = $ledger->draw('debit:team:w1', $this->usd(8), product: null, at: $this->at('2026-12-10'));

        $this->assertFalse($first->repeated);
        $this->assertTrue($again->repeated);
        $this->assertEquals($first->entries, $again->entries);
        $this->assertSame(3, $again->shortfall->micros);
        $this->assertCount(3, $ledger->entries());
        $this->assertSame(-3, $ledger->balance()->micros);
    }

    public function testAnExpiredGrantsRemainderExpiresOnce(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 40, '2026-12-01', expires: '2027-01-01'));
        $ledger->draw('debit:team:w1', $this->usd(15), product: null, at: $this->at('2026-12-10'));

        $this->assertSame([], $ledger->expire($this->at('2026-12-31')));
        $expired = $ledger->expire($this->at('2027-01-01'));
        $again = $ledger->expire($this->at('2027-02-01'));

        $this->assertSame([['promotion', -25]], $this->moves($expired));
        $this->assertSame(Kind::Expiry, $expired[0]->kind);
        $this->assertSame([], $again);
        $this->assertSame(0, $ledger->balance()->micros);
    }

    public function testAGrantPaysOutstandingArrearsFirstAndIsRecordedOnce(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));

        $topUp = $this->grant('invoice1', Source::AutoPurchase, 25, '2026-12-11');

        $entries = $ledger->grant($topUp);
        $again = $ledger->grant($topUp);

        $this->assertSame([['invoice1', 25], ['invoice1', -10], [null, 10]], $this->moves($entries));
        $this->assertSame([Kind::Grant, Kind::Settlement, Kind::Settlement], \array_map(static fn (Entry $entry): Kind => $entry->kind, $entries));
        $this->assertSame($this->moves($entries), $this->moves($again));
        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame(15, $ledger->remaining('invoice1')->micros);
        $this->assertSame(15, $ledger->balance()->micros);
    }

    public function testALedgerRebuiltFromItsEntriesHoldsTheSameBalancesAndRecognisesPastDraws(): void
    {
        $grants = [
            $this->grant('plan', Source::Plan, 100, '2026-12-01', expires: '2027-01-01'),
            $this->grant('purchase', Source::Purchase, 60, '2026-12-02'),
        ];
        $ledger = new Ledger('USD');
        foreach ($grants as $grant) {
            $ledger->grant($grant);
        }
        $ledger->draw('debit:team:w1', $this->usd(130), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(50), product: null, at: $this->at('2026-12-11'));

        $topUp = $ledger->grant($this->grant('topUp', Source::AutoPurchase, 40, '2026-12-12'));
        $grants[] = $this->grant('topUp', Source::AutoPurchase, 40, '2026-12-12');

        $rebuilt = new Ledger('USD', $grants, $ledger->entries());

        $this->assertSame($ledger->balance()->micros, $rebuilt->balance()->micros);
        $this->assertSame($ledger->arrears()->micros, $rebuilt->arrears()->micros);
        foreach (['plan', 'purchase', 'topUp'] as $id) {
            $this->assertSame($ledger->remaining($id)->micros, $rebuilt->remaining($id)->micros, $id);
        }
        $this->assertTrue($rebuilt->draw('debit:team:w2', $this->usd(50), product: null, at: $this->at('2026-12-11'))->repeated);
        $this->assertSame($this->moves($topUp), $this->moves($rebuilt->grant($grants[2])));
        $this->assertSame(20, $rebuilt->balance()->micros);
    }

    public function testARebuildAcceptsTheEntriesInAnyOrder(): void
    {
        $grants = [
            $this->grant('promotion', Source::Promotion, 30, '2026-12-01', expires: '2026-12-20'),
            $this->grant('topUp', Source::AutoPurchase, 25, '2026-12-12'),
        ];
        $ledger = new Ledger('USD');
        $ledger->grant($grants[0]);
        $ledger->draw('debit:team:w1', $this->usd(40), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($grants[1]);
        $ledger->expire($this->at('2026-12-21'));

        $written = $ledger->entries();
        $byKey = $written;
        \usort($byKey, static fn (Entry $a, Entry $b): int => \strcmp($a->key, $b->key));

        foreach (['reversed' => \array_reverse($written), 'by key' => $byKey] as $order => $entries) {
            $rebuilt = new Ledger('USD', $grants, $entries);
            $this->assertSame($ledger->balance()->micros, $rebuilt->balance()->micros, $order);
            $this->assertSame($ledger->arrears()->micros, $rebuilt->arrears()->micros, $order);
            $this->assertSame($ledger->remaining('topUp')->micros, $rebuilt->remaining('topUp')->micros, $order);
        }
        $this->assertSame(15, $ledger->balance()->micros);
    }

    public function testAWindowThatAnAlreadyExpiredGrantCoveredIsRefusedInsteadOfChargedToOtherMoney(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 10, '2026-12-01', expires: '2026-12-15'));
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->expire($this->at('2026-12-16'));

        try {
            $ledger->draw('debit:team:late', $this->usd(10), product: null, at: $this->at('2026-12-14'));
            $this->fail('Charged a window from before an expiry that already ran');
        } catch (\LogicException) {
            $this->assertSame(50, $ledger->remaining('purchase')->micros);
        }
        $after = $ledger->draw('debit:team:later', $this->usd(10), product: null, at: $this->at('2026-12-16'));
        $this->assertSame([['purchase', -10]], $this->moves($after->entries));
    }

    public function testOnlyAnUnscopedGrantActiveAtTheTimePaysArrears(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('nextCycle', Source::Plan, 25, '2026-12-20'));
        $ledger->draw('debit:team:w1', $this->usd(10), 'storage', $this->at('2026-12-10'));

        $scoped = $ledger->grant($this->grant('ai', Source::Purchase, 25, '2026-12-11', scope: 'ai'));
        $this->assertSame([['ai', 25]], $this->moves($scoped));
        $this->assertSame([], $ledger->settle($this->at('2026-12-15')));
        $this->assertSame(10, $ledger->arrears()->micros);

        $settled = $ledger->settle($this->at('2026-12-20'));

        $this->assertSame([['nextCycle', -10], [null, 10]], $this->moves($settled));
        $this->assertSame($this->moves($settled), $this->moves($ledger->settle($this->at('2026-12-20'))));
        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame(25, $ledger->remaining('ai')->micros);
        $this->assertSame(15, $ledger->remaining('nextCycle')->micros);
    }

    public function testAVoidTakesBackWhatIsLeftAndOwesWhatWasSpent(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('invoice1', Source::Purchase, 25, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(15), product: null, at: $this->at('2026-12-10'));

        $void = $ledger->void('refund1', 'invoice1', $this->usd(25), $this->at('2026-12-11'));
        $again = $ledger->void('refund1', 'invoice1', $this->usd(25), $this->at('2026-12-11'));

        $this->assertSame([['invoice1', -10], [null, -15]], $this->moves($void->entries));
        $this->assertSame(15, $void->shortfall->micros);
        $this->assertTrue($again->repeated);
        $this->assertSame(0, $ledger->remaining('invoice1')->micros);
        $this->assertSame(15, $ledger->arrears()->micros);
        $this->assertSame(-15, $ledger->balance()->micros);
    }

    public function testRefusesARepeatedOperationWithAnotherAmountAndTheLedgersOwnPrefixes(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('a', Source::Purchase, 50, '2026-12-01'));
        $ledger->draw('debit:team:w1:storage', $this->usd(10), 'storage', $this->at('2026-12-10'));

        foreach ([['debit:team:w1:storage', 12], ['grant:a', 1], ['settle:x', 1], ['expire:a', 1], ['void:x', 1], ['correct:x', 1]] as [$operation, $micros]) {
            try {
                $ledger->draw($operation, $this->usd($micros), 'storage', $this->at('2026-12-10'));
                $this->fail("Accepted draw {$operation} for {$micros}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(40, $ledger->balance()->micros);
    }

    public function testAGrantRecordedAgainMustCarryTheSameTermsAtStoragePrecision(): void
    {
        $ledger = new Ledger('USD');
        $granted = new \DateTimeImmutable('2026-12-01T10:00:00.123456Z');
        $ledger->grant(new Grant('inv1', Source::Purchase, $this->usd(25), $granted));

        $reloaded = new Grant('inv1', Source::Purchase, $this->usd(25), new \DateTimeImmutable('2026-12-01T10:00:00.123Z'));
        $this->assertSame([['inv1', 25]], $this->moves($ledger->grant($reloaded)));

        $this->expectException(\InvalidArgumentException::class);
        $ledger->grant(new Grant('inv1', Source::Purchase, $this->usd(50), $granted));
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testGrantIdsThatCouldCollideWithEntryKeysAreRefused(): void
    {
        foreach (['arrears', 'settlement', 'debit', 'a:b', ''] as $id) {
            try {
                new Grant($id, Source::Purchase, $this->usd(1), $this->at('2026-12-01'));
                $this->fail("Accepted grant id '{$id}'");
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testTiesBurnInTheSameOrderWhateverOrderTheGrantsWereRecordedIn(): void
    {
        $orders = [];
        foreach ([['1000', '1e3', 'b'], ['b', '1e3', '1000']] as $ids) {
            $ledger = new Ledger('USD');
            foreach ($ids as $id) {
                $ledger->grant($this->grant($id, Source::Purchase, 1, '2026-12-01'));
            }
            $orders[] = \array_column($this->moves($ledger->draw('debit:team:w1', $this->usd(3), product: null, at: $this->at('2026-12-02'))->entries), 0);
        }

        $this->assertSame(['1000', '1e3', 'b'], $orders[0]);
        $this->assertSame($orders[0], $orders[1]);
    }

    public function testAnExplicitPriorityBurnsBeforeEveryOtherRule(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 10, '2026-12-01', expires: '2026-12-31'));
        $ledger->grant(new Grant('contract', Source::Purchase, $this->usd(10), $this->at('2026-12-01'), priority: -1));

        $draw = $ledger->draw('debit:team:w1', $this->usd(5), product: null, at: $this->at('2026-12-02'));

        $this->assertSame([['contract', -5]], $this->moves($draw->entries));
    }

    public function testAWindowAFullySpentExpiredGrantCoveredIsRefusedToo(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 10, '2026-12-01', expires: '2026-12-15'));
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->draw('debit:team:w2', $this->usd(10), product: null, at: $this->at('2026-12-13'));
        $this->assertSame([], $ledger->expire($this->at('2026-12-16')));

        $this->expectException(\LogicException::class);
        $ledger->draw('debit:team:w1', $this->usd(5), product: null, at: $this->at('2026-12-12'));
    }

    public function testAnOverflowingOperationLeavesTheLedgerAsItWas(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd(\PHP_INT_MAX), product: null, at: $this->at('2026-12-10'));

        try {
            $ledger->draw('debit:team:w2', $this->usd(\PHP_INT_MAX), product: null, at: $this->at('2026-12-11'));
            $this->fail('Accepted arrears beyond the largest amount');
        } catch (\OverflowException) {
            $this->assertCount(1, $ledger->entries());
            $this->assertSame(\PHP_INT_MAX, $ledger->arrears()->micros);
            $this->assertSame(-\PHP_INT_MAX, $ledger->balance()->micros);
        }
    }

    public function testAZeroDrawIsRecordedSoItsOperationCannotBeReusedForAnotherAmount(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('a', Source::Purchase, 50, '2026-12-01'));

        $this->assertFalse($ledger->draw('debit:team:idle', $this->usd(0), product: null, at: $this->at('2026-12-10'))->repeated);
        $this->assertTrue($ledger->draw('debit:team:idle', $this->usd(0), product: null, at: $this->at('2026-12-10'))->repeated);

        $this->expectException(\InvalidArgumentException::class);
        $ledger->draw('debit:team:idle', $this->usd(10), product: null, at: $this->at('2026-12-10'));
    }

    public function testAmountsSubtractTheSmallestIntegerWhereTheResultFits(): void
    {
        $min = new Amount(\PHP_INT_MIN, 'USD');

        $this->assertSame(0, $min->minus($min)->micros);
        $this->assertSame(\PHP_INT_MAX, new Amount(-1, 'USD')->minus($min)->micros);
        $this->expectException(\OverflowException::class);
        $this->usd(0)->minus($min);
    }

    public function testARebuildOfArrearsWhoseRunningTotalWouldOverflowInAnotherOrderStillSucceeds(): void
    {
        $large = \PHP_INT_MAX - 10;
        $grant = $this->grant('topUp', Source::AutoPurchase, $large, '2026-12-11');
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd($large), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($grant);
        $ledger->draw('debit:team:w2', $this->usd($large), product: null, at: $this->at('2026-12-12'));

        $arrearsFirst = $ledger->entries();
        \usort($arrearsFirst, static fn (Entry $a, Entry $b): int => ($b->kind === Kind::Arrears) <=> ($a->kind === Kind::Arrears));

        $rebuilt = new Ledger('USD', [$grant], $arrearsFirst);

        $this->assertSame(Kind::Arrears, $arrearsFirst[1]->kind);
        $this->assertSame($large, $rebuilt->arrears()->micros);
        $this->assertSame(0, $rebuilt->remaining('topUp')->micros);
    }

    public function testAReinstatementGivesBackAnOverchargeUpToTheGrantsOriginalAmount(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(30), product: null, at: $this->at('2026-12-10'));

        $partial = $ledger->reinstate('adjust:team:w1:purchase', 'purchase', $this->usd(12), $this->at('2026-12-11'), 'debit:team:w1');
        $capped = $ledger->reinstate('adjust:team:w1b:purchase', 'purchase', $this->usd(40), $this->at('2026-12-11'), 'debit:team:w1');
        $again = $ledger->reinstate('adjust:team:w1:purchase', 'purchase', $this->usd(12), $this->at('2026-12-11'), 'debit:team:w1');

        $this->assertSame([['purchase', 12]], $this->moves($partial->entries));
        $this->assertSame(Kind::Reinstate, $partial->entries[0]->kind);
        $this->assertSame(0, $partial->shortfall->micros);
        $this->assertSame([['purchase', 18]], $this->moves($capped->entries));
        $this->assertSame(22, $capped->shortfall->micros);
        $this->assertTrue($again->repeated);
        $this->assertSame(50, $ledger->remaining('purchase')->micros);
    }

    public function testNothingIsReinstatedToAnExpiredGrant(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 20, '2026-12-01', expires: '2026-12-15'));
        $ledger->draw('debit:team:w1', $this->usd(20), product: null, at: $this->at('2026-12-10'));

        $late = $ledger->reinstate('adjust:team:w1:promotion', 'promotion', $this->usd(5), $this->at('2026-12-16'), 'debit:team:w1');

        $this->assertSame([], $late->entries);
        $this->assertSame(5, $late->shortfall->micros);
        $this->assertSame(0, $ledger->remaining('promotion')->micros);
        $this->assertTrue($ledger->reinstate('adjust:team:w1:promotion', 'promotion', $this->usd(5), $this->at('2026-12-16'), 'debit:team:w1')->repeated);
    }

    public function testAReinstatedUnscopedGrantPaysOpenArrears(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 10, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(4), product: null, at: $this->at('2026-12-11'));

        $reinstated = $ledger->reinstate('adjust:team:w1:purchase', 'purchase', $this->usd(6), $this->at('2026-12-12'), 'debit:team:w1');

        $this->assertSame([['purchase', 6], ['purchase', -4], [null, 4]], $this->moves($reinstated->entries));
        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame(2, $ledger->balance()->micros);
    }

    public function testAVoidOwesOnlyWhatWasSpentNotWhatExpired(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Purchase, 25, '2026-12-01', expires: '2026-12-15'));
        $ledger->draw('debit:team:w1', $this->usd(15), product: null, at: $this->at('2026-12-10'));
        $ledger->expire($this->at('2026-12-16'));

        $void = $ledger->void('refund1', 'promotion', $this->usd(25), $this->at('2026-12-17'));

        $this->assertSame([[null, -15]], $this->moves($void->entries));
        $this->assertSame(15, $void->shortfall->micros);
        $this->assertSame(15, $ledger->arrears()->micros);
    }

    public function testARetriedReinstatementOrVoidMustAskForTheSameAmountEvenAfterARebuild(): void
    {
        $grant = $this->grant('purchase', Source::Purchase, 50, '2026-12-01');
        $ledger = new Ledger('USD');
        $ledger->grant($grant);
        $ledger->draw('debit:team:w1', $this->usd(45), product: null, at: $this->at('2026-12-10'));
        $ledger->reinstate('adjust:team:w1:purchase', 'purchase', $this->usd(12), $this->at('2026-12-11'), 'debit:team:w1');
        $ledger->void('refund1', 'purchase', $this->usd(60), $this->at('2026-12-12'));

        $rebuilt = new Ledger('USD', [$grant], $ledger->entries(), $ledger->requested());

        foreach ([$ledger, $rebuilt] as $copy) {
            $this->assertTrue($copy->reinstate('adjust:team:w1:purchase', 'purchase', $this->usd(12), $this->at('2026-12-11'), 'debit:team:w1')->repeated);
            $this->assertTrue($copy->void('refund1', 'purchase', $this->usd(60), $this->at('2026-12-12'))->repeated);
            foreach ([fn (): \Utopia\Pay\Balance\Draw => $copy->reinstate('adjust:team:w1:purchase', 'purchase', $this->usd(13), $this->at('2026-12-11'), 'debit:team:w1'), fn (): \Utopia\Pay\Balance\Draw => $copy->void('refund1', 'purchase', $this->usd(50), $this->at('2026-12-12'))] as $retry) {
                try {
                    $retry();
                    $this->fail('Accepted a retry for another amount');
                } catch (\InvalidArgumentException) {
                    $this->assertSame($ledger->balance()->micros, $copy->balance()->micros);
                }
            }
        }
    }

    public function testAZeroDrawRebuiltWithItsRequestedAmountIsStillRecognised(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:idle', $this->usd(0), product: null, at: $this->at('2026-12-10'));

        $rebuilt = new Ledger('USD', [], $ledger->entries(), $ledger->requested());

        $this->assertTrue($rebuilt->draw('debit:team:idle', $this->usd(0), product: null, at: $this->at('2026-12-10'))->repeated);
        $this->expectException(\InvalidArgumentException::class);
        $rebuilt->draw('debit:team:idle', $this->usd(3), product: null, at: $this->at('2026-12-10'));
    }

    public function testAWaiverCancelsOnlyTheArrearsTheOverstatedDebitCreated(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 10, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(16), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(4), product: null, at: $this->at('2026-12-11'));

        $waiver = $ledger->waive('debit:team:w1:12-12', 'debit:team:w1', $this->usd(9), $this->at('2026-12-12'));
        $again = $ledger->waive('debit:team:w1:12-12', 'debit:team:w1', $this->usd(9), $this->at('2026-12-12'));

        $this->assertSame([[null, 6]], $this->moves($waiver->entries));
        $this->assertSame(Kind::Waive, $waiver->entries[0]->kind);
        $this->assertSame(3, $waiver->shortfall->micros);
        $this->assertTrue($again->repeated);
        $this->assertSame(4, $ledger->arrears()->micros);
        $this->assertSame(0, $ledger->remaining('purchase')->micros);
    }

    public function testAWaiverCannotCancelArrearsAnotherDebitCreatedAfterItsOwnWerePaid(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:a', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($this->grant('topUp', Source::AutoPurchase, 10, '2026-12-11'));
        $ledger->draw('debit:team:b', $this->usd(5), product: null, at: $this->at('2026-12-12'));

        $waiver = $ledger->waive('debit:team:a:12-13', 'debit:team:a', $this->usd(5), $this->at('2026-12-13'));

        $this->assertSame([], $waiver->entries);
        $this->assertSame(5, $waiver->shortfall->micros);
        $this->assertSame(5, $ledger->arrears()->micros);
    }

    public function testPaymentsRecordWhichArrearsTheyPaySoEqualTimestampsCannotMisattribute(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('zzz', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($this->grant('topUp', Source::AutoPurchase, 10, '2026-12-10'));
        $ledger->draw('aaa', $this->usd(5), product: null, at: $this->at('2026-12-10'));

        $waiver = $ledger->waive('zzz:fix', 'zzz', $this->usd(5), $this->at('2026-12-11'));
        $shuffled = new Ledger('USD', [$this->grant('topUp', Source::AutoPurchase, 10, '2026-12-10')], \array_reverse($ledger->entries()));

        $this->assertSame([], $waiver->entries);
        $this->assertSame(5, $ledger->arrears()->micros);
        $this->assertSame(5, $shuffled->arrears()->micros);
        $this->assertSame([], $shuffled->waive('zzz:fix2', 'zzz', $this->usd(5), $this->at('2026-12-11'))->entries);
    }

    public function testLaterCorrectionsOfTheSameDebitAddUpToWhatItStillOwes(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));

        $first = $ledger->waive('debit:team:w1:12-11', 'debit:team:w1', $this->usd(4), $this->at('2026-12-11'));
        $second = $ledger->waive('debit:team:w1:12-12', 'debit:team:w1', $this->usd(9), $this->at('2026-12-12'));

        $this->assertSame(0, $first->shortfall->micros);
        $this->assertSame([[null, 6]], $this->moves($second->entries));
        $this->assertSame(3, $second->shortfall->micros);
        $this->assertSame(0, $ledger->arrears()->micros);
    }

    public function testAGrantPaysTheOldestArrearsFirstAndSaysSo(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd(4), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(4), product: null, at: $this->at('2026-12-11'));

        $entries = $ledger->grant($this->grant('topUp', Source::AutoPurchase, 5, '2026-12-12'));

        $this->assertSame(
            [['topUp', 5, null], ['topUp', -4, 'debit:team:w1'], ['topUp', -1, 'debit:team:w2'], [null, 4, 'debit:team:w1'], [null, 1, 'debit:team:w2']],
            \array_map(static fn (Entry $entry): array => [$entry->grantId, $entry->amount->micros, $entry->against], $entries),
        );
        $this->assertSame([], $ledger->waive('w1:fix', 'debit:team:w1', $this->usd(4), $this->at('2026-12-13'))->entries);
        $this->assertSame([[null, 3]], $this->moves($ledger->waive('w2:fix', 'debit:team:w2', $this->usd(4), $this->at('2026-12-13'))->entries));
    }

    public function testDebitsNamedLikeNumbersAreSettledLikeAnyOther(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('123', $this->usd(4), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('7', $this->usd(2), product: null, at: $this->at('2026-12-11'));

        $entries = $ledger->grant($this->grant('topUp', Source::AutoPurchase, 10, '2026-12-12'));

        $this->assertSame(['123', '7'], \array_values(\array_filter(\array_map(static fn (Entry $entry): ?string => $entry->grantId === null ? $entry->against : null, $entries))));
        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame([], $ledger->waive('7:fix', '7', $this->usd(2), $this->at('2026-12-13'))->entries);
    }

    public function testEachSettlementSaysWhichGrantPaidWhichDebit(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd(4), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(4), product: null, at: $this->at('2026-12-11'));
        $ledger->grant($this->grant('a', Source::Purchase, 3, '2026-12-12'));

        $entries = $ledger->settle($this->at('2026-12-13'));
        $this->assertSame([], $entries);

        $paid = $ledger->grant($this->grant('b', Source::Purchase, 10, '2026-12-13'));

        $this->assertSame(
            [['b', 10, null], ['b', -1, 'debit:team:w1'], ['b', -4, 'debit:team:w2'], [null, 1, 'debit:team:w1'], [null, 4, 'debit:team:w2']],
            \array_map(static fn (Entry $entry): array => [$entry->grantId, $entry->amount->micros, $entry->against], $paid),
        );
    }

    public function testTheOldestDebtIsPaidFirstWhateverItsKey(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:b', $this->usd(4), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:a', $this->usd(4), product: null, at: $this->at('2026-12-11'));

        $paid = $ledger->grant($this->grant('topUp', Source::AutoPurchase, 5, '2026-12-12'));

        $this->assertSame([['topUp', -4, 'debit:team:b'], ['topUp', -1, 'debit:team:a']], \array_map(static fn (Entry $entry): array => [$entry->grantId, $entry->amount->micros, $entry->against], \array_slice($paid, 1, 2)));
        $this->assertSame(['debit:team:a'], \array_keys($ledger->snapshot()->debts));
    }

    public function testARefundAfterAReinstatementCannotTakeBackMoreThanTheGrantPaid(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('invoice1', Source::Purchase, 25, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(15), product: null, at: $this->at('2026-12-10'));
        $ledger->void('invoice1:refund1', 'invoice1', $this->usd(25), $this->at('2026-12-11'));
        $ledger->grant($this->grant('invoice2', Source::Purchase, 20, '2026-12-11'));
        $ledger->reinstate('adjust:w1', 'invoice1', $this->usd(15), $this->at('2026-12-12'), 'debit:team:w1');

        $dispute = $ledger->void('invoice1:dispute1', 'invoice1', $this->usd(25), $this->at('2026-12-13'));

        $this->assertSame([], $dispute->entries);
        $this->assertSame(15, $ledger->remaining('invoice1')->micros);
        $this->assertSame(20, $ledger->balance()->micros);
    }

    public function testRefundsOfOneGrantNeverOweMoreThanWasSpentFromIt(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('invoice1', Source::Purchase, 25, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(15), product: null, at: $this->at('2026-12-10'));

        $first = $ledger->void('invoice1:refund1', 'invoice1', $this->usd(20), $this->at('2026-12-11'));
        $second = $ledger->void('invoice1:refund2', 'invoice1', $this->usd(20), $this->at('2026-12-12'));
        $dispute = $ledger->void('invoice1:dispute1', 'invoice1', $this->usd(25), $this->at('2026-12-13'));

        $this->assertSame([['invoice1', -10], [null, -10]], $this->moves($first->entries));
        $this->assertSame([[null, -5]], $this->moves($second->entries));
        $this->assertSame([], $dispute->entries);
        $this->assertSame('invoice1', $first->entries[1]->against);
        $this->assertSame(15, $ledger->arrears()->micros);
        $this->assertSame(-15, $ledger->balance()->micros);
    }

    public function testACorrectionWaivesTheOpenArrearsThenGivesBackToTheGrantsThatPaidLastFirst(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('plan', Source::Plan, 10, '2026-12-01', expires: '2027-01-01'));
        $ledger->grant($this->grant('purchase', Source::Purchase, 20, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(40), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($this->grant('topUp', Source::AutoPurchase, 6, '2026-12-11'));

        $correction = $ledger->correct('debit:team:w1', $this->usd(15), $this->at('2026-12-12'));

        $this->assertSame(
            [[null, 4, 'debit:team:w1'], ['topUp', 6, 'debit:team:w1'], ['purchase', 5, 'debit:team:w1']],
            \array_map(static fn (Entry $entry): array => [$entry->grantId, $entry->amount->micros, $entry->against], $correction->entries),
        );
        $this->assertSame([Kind::Waive, Kind::Reinstate, Kind::Reinstate], \array_map(static fn (Entry $entry): Kind => $entry->kind, $correction->entries));
        $this->assertSame(0, $correction->shortfall->micros);
        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame(0, $ledger->remaining('plan')->micros);
        $this->assertSame(5, $ledger->remaining('purchase')->micros);
        $this->assertSame(6, $ledger->remaining('topUp')->micros);
        $this->assertSame(11, $ledger->balance()->micros);
    }

    public function testADebitIsCorrectedOnceForAtMostWhatItCharged(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));

        $first = $ledger->correct('debit:team:w1', $this->usd(4), $this->at('2026-12-11'));
        $again = $ledger->correct('debit:team:w1', $this->usd(4), $this->at('2026-12-11'));

        $this->assertTrue($again->repeated);
        $this->assertEquals($first->entries, $again->entries);
        $this->assertSame(44, $ledger->balance()->micros);
        foreach ([
            'another amount' => fn (): Draw => $ledger->correct('debit:team:w1', $this->usd(5), $this->at('2026-12-11')),
            'more than charged' => fn (): Draw => $ledger->correct('debit:team:w2', $this->usd(11), $this->at('2026-12-11')),
            'an unknown debit' => fn (): Draw => $ledger->correct('debit:team:never', $this->usd(1), $this->at('2026-12-11')),
            'a ledger operation' => fn (): Draw => $ledger->correct('grant:purchase', $this->usd(1), $this->at('2026-12-11')),
        ] as $case => $correction) {
            if ($case === 'more than charged') {
                $ledger->draw('debit:team:w2', $this->usd(10), product: null, at: $this->at('2026-12-10'));
            }
            try {
                $correction();
                $this->fail("Corrected {$case}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(34, $ledger->balance()->micros);
    }

    public function testACorrectionReturnsNothingThatAnExpiredGrantPaid(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 5, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($this->grant('promotion', Source::Promotion, 5, '2026-12-11', expires: '2026-12-15'));
        $ledger->expire($this->at('2026-12-16'));

        $correction = $ledger->correct('debit:team:w1', $this->usd(7), $this->at('2026-12-17'));

        $this->assertSame([['purchase', 2]], $this->moves($correction->entries));
        $this->assertSame(5, $correction->shortfall->micros);
        $this->assertSame(0, $ledger->remaining('promotion')->micros);
        $this->assertSame(2, $ledger->balance()->micros);
    }

    public function testARetriedCorrectionOrReinstatementReturnsTheSettlementsItsFirstCallMade(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(30), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(30), product: null, at: $this->at('2026-12-11'));
        $ledger->draw('debit:team:w3', $this->usd(8), product: null, at: $this->at('2026-12-12'));

        $correction = $ledger->correct('debit:team:w1', $this->usd(25), $this->at('2026-12-13'));
        $ledger->draw('debit:team:w4', $this->usd(20), product: null, at: $this->at('2026-12-13'));
        $reinstatement = $ledger->reinstate('adjust:w2', 'purchase', $this->usd(8), $this->at('2026-12-14'), 'debit:team:w2');

        $this->assertSame([['purchase', 25], ['purchase', -10], ['purchase', -8], [null, 10], [null, 8]], $this->moves($correction->entries));
        $this->assertSame([['purchase', 8], ['purchase', -8], [null, 8]], $this->moves($reinstatement->entries));
        foreach ([
            [$correction, $ledger->correct('debit:team:w1', $this->usd(25), $this->at('2026-12-13'))],
            [$reinstatement, $ledger->reinstate('adjust:w2', 'purchase', $this->usd(8), $this->at('2026-12-14'), 'debit:team:w2')],
        ] as [$first, $again]) {
            $this->assertTrue($again->repeated);
            $this->assertEquals($first->entries, $again->entries);
            $this->assertSame($first->shortfall->micros, $again->shortfall->micros);
        }
    }

    public function testACorrectionAfterASpentReinstatementGivesBackOnlyWhatTheDebitHasLeft(): void
    {
        foreach ([5 => 5, 6 => 4] as $reinstated => $expected) {
            $ledger = new Ledger('USD');
            $ledger->grant($this->grant('purchase', Source::Purchase, 10, '2026-12-01'));
            $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
            $ledger->reinstate('adjust:w1', 'purchase', $this->usd($reinstated), $this->at('2026-12-11'), 'debit:team:w1');
            $ledger->draw('debit:team:w2', $this->usd($reinstated), product: null, at: $this->at('2026-12-12'));

            $correction = $ledger->correct('debit:team:w1', $this->usd(10), $this->at('2026-12-13'));

            $this->assertSame([['purchase', $expected]], $this->moves($correction->entries), "after {$reinstated} reinstated");
            $this->assertSame(0, $correction->shortfall->micros);
            $this->assertSame($expected, $ledger->balance()->micros);
        }
    }

    public function testAReinstatementGivesAGrantOnlyWhatItPaidForThatDebit(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->grant($this->grant('other', Source::Purchase, 50, '2026-12-02'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->draw('debit:team:w2', $this->usd(60), product: null, at: $this->at('2026-12-11'));

        $wrongGrant = $ledger->reinstate('adjust:w1:other', 'other', $this->usd(10), $this->at('2026-12-12'), 'debit:team:w1');
        $first = $ledger->reinstate('adjust:w1:a', 'purchase', $this->usd(7), $this->at('2026-12-12'), 'debit:team:w1');
        $second = $ledger->reinstate('adjust:w1:b', 'purchase', $this->usd(7), $this->at('2026-12-12'), 'debit:team:w1');

        $this->assertSame([], $wrongGrant->entries);
        $this->assertSame(10, $wrongGrant->shortfall->micros);
        $this->assertSame([['purchase', 7]], $this->moves($first->entries));
        $this->assertSame([['purchase', 3]], $this->moves($second->entries));
        $this->assertSame(4, $second->shortfall->micros);
        $this->assertSame(30, $ledger->remaining('other')->micros);
    }

    public function testAReinstatementCanGiveBackWhatAGrantPaidThroughASettlement(): void
    {
        $ledger = new Ledger('USD');
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->grant($this->grant('topUp', Source::AutoPurchase, 10, '2026-12-11'));

        $reinstated = $ledger->reinstate('adjust:w1', 'topUp', $this->usd(4), $this->at('2026-12-12'), 'debit:team:w1');

        $this->assertSame([['topUp', 4]], $this->moves($reinstated->entries));
        $this->assertSame(4, $ledger->balance()->micros);
    }

    public function testACorrectedDebitTakesNoFurtherReinstatementOrWaiver(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 10, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(15), product: null, at: $this->at('2026-12-10'));
        $ledger->correct('debit:team:w1', $this->usd(2), $this->at('2026-12-11'));

        foreach ([
            'reinstatement' => fn (): Draw => $ledger->reinstate('adjust:w1', 'purchase', $this->usd(5), $this->at('2026-12-12'), 'debit:team:w1'),
            'waiver' => fn (): Draw => $ledger->waive('w1:fix', 'debit:team:w1', $this->usd(3), $this->at('2026-12-12')),
        ] as $case => $operation) {
            try {
                $operation();
                $this->fail("Accepted a {$case} after the debit was corrected");
            } catch (\LogicException) {
                $this->assertSame(0, $ledger->remaining('purchase')->micros);
                $this->assertSame(3, $ledger->arrears()->micros);
            }
        }
    }

    public function testACorrectionCountsWhatAnEarlierWaiverAlreadyGaveBack(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 5, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->waive('w1', 'debit:team:w1', $this->usd(5), $this->at('2026-12-11'));

        $correction = $ledger->correct('debit:team:w1', $this->usd(7), $this->at('2026-12-12'));
        $again = $ledger->correct('debit:team:w1', $this->usd(7), $this->at('2026-12-12'));

        $this->assertSame([['purchase', 2]], $this->moves($correction->entries));
        $this->assertSame(0, $correction->shortfall->micros);
        $this->assertSame($this->moves($correction->entries), $this->moves($again->entries));
        $this->assertSame(0, $again->shortfall->micros);
        $this->assertSame(2, $ledger->remaining('purchase')->micros);
        $this->assertSame(0, $ledger->arrears()->micros);
    }

    public function testACorrectionSmallerThanAnEarlierWaiverGivesNothingMore(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 5, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->waive('w1', 'debit:team:w1', $this->usd(5), $this->at('2026-12-11'));

        $correction = $ledger->correct('debit:team:w1', $this->usd(3), $this->at('2026-12-12'));

        $this->assertSame([], $correction->entries);
        $this->assertSame(0, $correction->shortfall->micros);
        $this->assertSame(0, $ledger->remaining('purchase')->micros);
    }

    public function testACorrectionNeverGivesAGrantMoreThanItWasGranted(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 10, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(10), product: null, at: $this->at('2026-12-10'));
        $ledger->reinstate('adjust:w1', 'purchase', $this->usd(6), $this->at('2026-12-11'), 'debit:team:w1');

        $correction = $ledger->correct('debit:team:w1', $this->usd(10), $this->at('2026-12-12'));

        $this->assertSame([['purchase', 4]], $this->moves($correction->entries));
        $this->assertSame(0, $correction->shortfall->micros);
        $this->assertSame(10, $ledger->remaining('purchase')->micros);
    }

    public function testNothingExpiresPastTheLastWindowDrawnAndThatWindowNeverMovesBack(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 10, '2026-12-01', expires: '2026-12-05'));
        $ledger->advance($this->at('2026-12-04'));

        try {
            $ledger->expire($this->at('2026-12-06'));
            $this->fail('Expired past drawnThrough');
        } catch (\LogicException) {
            $this->assertSame(10, $ledger->remaining('promotion')->micros);
            $this->assertNull($ledger->snapshot()->expiredThrough);
        }
        $this->expectException(\LogicException::class);
        $ledger->advance($this->at('2026-12-03'));
    }

    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function testRefusesEntriesThatWouldBreakTheLedger(): void
    {
        $grant = $this->grant('a', Source::Purchase, 5, '2026-12-01');
        $granted = new Entry('grant:a', Kind::Grant, $this->usd(5), 'a', $this->at('2026-12-01'));
        $refusals = [
            'recorded twice' => [[$grant], [$granted, $granted]],
            'below zero' => [[$grant], [$granted, new Entry('debit:w1', Kind::Debit, $this->usd(-6), 'a', $this->at('2026-12-02'))]],
            'unknown grant' => [[], [new Entry('debit:w1', Kind::Debit, $this->usd(-1), 'missing', $this->at('2026-12-02'))]],
            'other unit' => [[], [new Entry('debit:w1', Kind::Arrears, new Amount(-1, 'EUR'), grantId: null, at: $this->at('2026-12-02'))]],
            'wrong sign' => [[$grant], [new Entry('grant:a', Kind::Grant, $this->usd(-5), 'a', $this->at('2026-12-01'))]],
            'arrears on a grant' => [[$grant], [$granted, new Entry('debit:w1', Kind::Arrears, $this->usd(-1), 'a', $this->at('2026-12-02'))]],
            'settles more than owed' => [[], [new Entry('settle:a', Kind::Settlement, $this->usd(1), grantId: null, at: $this->at('2026-12-02'))]],
            'a settlement adding to a grant' => [[$grant], [$granted, new Entry('settle:x', Kind::Settlement, $this->usd(1000), 'a', $this->at('2026-12-02'))]],
            'a grant entry for another amount' => [[$grant], [new Entry('grant:a', Kind::Grant, $this->usd(999), 'a', $this->at('2026-12-01'))]],
            'a settlement of more than that debit owes' => [[], [new Entry('debit:w1', Kind::Arrears, $this->usd(-3), grantId: null, at: $this->at('2026-12-02')), new Entry('debit:w2', Kind::Arrears, $this->usd(-3), grantId: null, at: $this->at('2026-12-02')), new Entry('settle:x', Kind::Settlement, $this->usd(4), grantId: null, at: $this->at('2026-12-03'), against: 'debit:w1')]],
            'a grant taken above its amount' => [[$grant], [$granted, new Entry('reinstate:x', Kind::Reinstate, $this->usd(1), 'a', $this->at('2026-12-02'))]],
            'a grant entry written by another operation' => [[$grant], [$granted, new Entry('grant:again', Kind::Grant, $this->usd(5), 'a', $this->at('2026-12-01'))]],
        ];

        foreach ($refusals as $case => [$grants, $entries]) {
            try {
                new Ledger('USD', $grants, $entries);
                $this->fail("Accepted a ledger whose entries are {$case}");
            } catch (\InvalidArgumentException) {
            }
        }
    }

    private function grant(string $id, Source $source, int $micros, string $granted, ?string $expires = null, ?string $scope = null): Grant
    {
        return new Grant($id, $source, $this->usd($micros), $this->at($granted), $expires === null ? null : $this->at($expires), $scope);
    }

    private function usd(int $micros): Amount
    {
        return new Amount($micros, 'USD');
    }

    private function at(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date . 'T00:00:00Z');
    }

    /**
     * @param list<Entry> $entries
     * @return list<array{?string, int}>
     */
    private function moves(array $entries): array
    {
        return \array_map(static fn (Entry $entry): array => [$entry->grantId, $entry->amount->micros], $entries);
    }
}
