<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Balance;

use PHPUnit\Framework\TestCase;
use Utopia\Pay\Balance\Amount;
use Utopia\Pay\Balance\Entry;
use Utopia\Pay\Balance\Entry\Kind;
use Utopia\Pay\Balance\Grant;
use Utopia\Pay\Balance\Grant\Source;
use Utopia\Pay\Balance\Ledger;

final class RestateTest extends TestCase
{
    public function testRaisingTheTargetDrawsOnlyTheDifference(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));

        $first = $ledger->restate('team1-c1', 'run1', $this->usd(30), $this->at('2026-12-02 10:00'));
        $second = $ledger->restate('team1-c1', 'run2', $this->usd(45), $this->at('2026-12-02 11:00'));
        $same = $ledger->restate('team1-c1', 'run3', $this->usd(45), $this->at('2026-12-02 12:00'));

        $this->assertSame([['purchase', -30]], $this->moves($first->entries));
        $this->assertSame([['purchase', -15]], $this->moves($second->entries));
        $this->assertSame([], $same->entries);
        $this->assertSame(45, $ledger->booked('team1-c1')->micros);
        $this->assertSame(55, $ledger->remaining('purchase')->micros);
    }

    public function testLoweringTheTargetTwiceBySameAmountGivesBothBackToTheGrantThatPaid(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(60), $this->at('2026-12-02 10:00'));

        $down1 = $ledger->restate('team1-c1', 'run2', $this->usd(40), $this->at('2026-12-02 11:00'));
        $down2 = $ledger->restate('team1-c1', 'run3', $this->usd(20), $this->at('2026-12-02 12:00'));

        $this->assertSame([['purchase', 20]], $this->moves($down1->entries));
        $this->assertSame([['purchase', 20]], $this->moves($down2->entries));
        $this->assertSame(0, $down2->shortfall->micros);
        $this->assertSame(20, $ledger->booked('team1-c1')->micros);
        $this->assertSame(80, $ledger->remaining('purchase')->micros);
    }

    public function testALowerTargetWaivesOpenArrearsBeforeGivingAnythingBack(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 50, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(80), $this->at('2026-12-02 10:00'));

        $down1 = $ledger->restate('team1-c1', 'run2', $this->usd(60), $this->at('2026-12-02 11:00'));
        $down2 = $ledger->restate('team1-c1', 'run3', $this->usd(40), $this->at('2026-12-02 12:00'));

        $this->assertSame([[Kind::Waive, null, 20]], $this->kinds($down1->entries));
        $this->assertSame([[Kind::Waive, null, 10], [Kind::Reinstate, 'purchase', 10]], $this->kinds($down2->entries));
        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame(10, $ledger->remaining('purchase')->micros);
        $this->assertSame(40, $ledger->booked('team1-c1')->micros);
    }

    public function testAGivenBackAmountSettlesOtherOpenArrears(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 50, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(50), $this->at('2026-12-02 10:00'));
        $ledger->restate('team1-c2', 'run1', $this->usd(15), $this->at('2026-12-03 10:00'));

        $down = $ledger->restate('team1-c1', 'run2', $this->usd(30), $this->at('2026-12-03 11:00'));

        $this->assertSame(0, $ledger->arrears()->micros);
        $this->assertSame(5, $ledger->remaining('purchase')->micros);
        $this->assertContains([Kind::Settlement, 'purchase', -15], $this->kinds($down->entries));
        $this->assertSame(30, $ledger->booked('team1-c1')->micros);
        $this->assertSame(15, $ledger->booked('team1-c2')->micros);
    }

    public function testARepeatedRunReturnsItsFirstOutcomeAndAnotherTargetUnderTheSameKeyIsRefused(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 50, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(80), $this->at('2026-12-02 10:00'));

        $down = $ledger->restate('team1-c1', 'run2', $this->usd(40), $this->at('2026-12-02 11:00'));

        $again = $ledger->restate('team1-c1', 'run2', $this->usd(40), $this->at('2026-12-02 11:00'));

        $this->assertTrue($again->repeated);
        $this->assertSame($this->kinds($down->entries), $this->kinds($again->entries));
        $this->assertSame($down->shortfall->micros, $again->shortfall->micros);
        $this->assertSame(40, $ledger->booked('team1-c1')->micros);

        $this->expectException(\InvalidArgumentException::class);
        $ledger->restate('team1-c1', 'run2', $this->usd(41), $this->at('2026-12-02 11:00'));
    }

    public function testAnIncreaseIsDrawnFromGrantsActiveAtTheRunAndNothingExpiresPastWhatWasDrawn(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', 30, '2026-12-01', expires: '2026-12-02 12:00'));
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));

        $before = $ledger->restate('team1-c1', 'run1', $this->usd(20), $this->at('2026-12-02 11:00'));
        $ledger->advance($this->at('2026-12-02 11:00'));
        try {
            $ledger->expire($this->at('2026-12-02 12:00'));
            $this->fail('Expired past the last run drawn');
        } catch (\LogicException) {
        }

        $after = $ledger->restate('team1-c1', 'run2', $this->usd(50), $this->at('2026-12-02 12:10'));
        $ledger->advance($this->at('2026-12-02 12:10'));
        $expired = $ledger->expire($this->at('2026-12-02 12:10'));

        $this->assertSame([['promotion', -20]], $this->moves($before->entries));
        $this->assertSame([['purchase', -30]], $this->moves($after->entries));
        $this->assertSame([['promotion', -10]], $this->moves($expired));
        $this->assertSame(50, $ledger->booked('team1-c1')->micros);
    }

    public function testGivingBackToAnExpiredGrantReturnsAndExpiresItSoTheTargetStillHolds(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', 30, '2026-12-01', expires: '2026-12-02 12:00'));
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(20), $this->at('2026-12-02 11:00'));
        $ledger->restate('team1-c1', 'run2', $this->usd(50), $this->at('2026-12-02 12:10'));
        $ledger->advance($this->at('2026-12-02 12:10'));
        $ledger->expire($this->at('2026-12-02 12:10'));

        $down = $ledger->restate('team1-c1', 'run3', $this->usd(10), $this->at('2026-12-02 13:00'));

        $this->assertSame(
            [[Kind::Reinstate, 'purchase', 30], [Kind::Reinstate, 'promotion', 10], [Kind::Expiry, 'promotion', -10]],
            $this->kinds($down->entries),
        );
        $this->assertSame(10, $down->shortfall->micros);
        $this->assertSame(100, $ledger->remaining('purchase')->micros);
        $this->assertSame(0, $ledger->remaining('promotion')->micros);
        $this->assertSame(10, $ledger->booked('team1-c1')->micros);
    }

    public function testAShareOfAGrantPastItsExpiryIsLostEvenBeforeExpiryHasRun(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', 30, '2026-12-01', expires: '2026-12-02 12:00'));
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(20), $this->at('2026-12-02 11:00'));

        $down = $ledger->restate('team1-c1', 'run2', $this->usd(5), $this->at('2026-12-02 12:30'));
        $ledger->advance($this->at('2026-12-02 12:30'));
        $expired = $ledger->expire($this->at('2026-12-02 12:30'));

        $this->assertSame([[Kind::Reinstate, 'promotion', 15], [Kind::Expiry, 'promotion', -15]], $this->kinds($down->entries));
        $this->assertSame(15, $down->shortfall->micros);
        $this->assertSame([['promotion', -10]], $this->moves($expired));
        $this->assertSame(0, $ledger->remaining('promotion')->micros);
        $this->assertSame(5, $ledger->booked('team1-c1')->micros);
    }

    public function testAStreamRestatedToZeroIsBookedAtZeroLiveReplayedAndRestored(): void
    {
        $grants = [$this->grant('purchase', 100, '2026-12-01')];
        $ledger = new Ledger('USD');
        $ledger->grant($grants[0]);
        $ledger->restate('team1-c1', 'run1', $this->usd(0), $this->at('2026-12-02 10:00'));

        $replayed = new Ledger('USD', $grants, $ledger->entries(), $ledger->requested());
        $restored = Ledger::restore($ledger->snapshot(), $grants);

        $this->assertSame(['team1-c1' => 0], $ledger->snapshot()->booked);
        $this->assertSame(['team1-c1' => 0], $replayed->snapshot()->booked);
        $this->assertSame(['team1-c1' => 0], $restored->snapshot()->booked);
    }

    public function testARunInsideAnAlreadyExpiredGrantsWindowIsRefusedLikeADraw(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', 30, '2026-12-01', expires: '2026-12-02 12:00'));
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));
        $ledger->expire($this->at('2026-12-02 12:00'));

        try {
            $ledger->restate('team1-c1', 'run1', $this->usd(20), $this->at('2026-12-02 11:00'));
            $this->fail('A run the expired promotion covered was charged to other grants');
        } catch (\LogicException) {
        }

        $this->assertSame(0, $ledger->booked('team1-c1')->micros);
        $this->assertSame(100, $ledger->remaining('purchase')->micros);
        $this->assertSame([], \array_values(\array_filter($ledger->entries(), static fn (Entry $entry): bool => \str_starts_with($entry->operation, 'restate:'))));
    }

    public function testARestatedStreamReplaysFromItsEntriesInAnyOrder(): void
    {
        $grants = [$this->grant('purchase', 100, '2026-12-01')];
        $ledger = new Ledger('USD');
        $ledger->grant($grants[0]);
        $ledger->restate('team1-c1', 'run1', $this->usd(60), $this->at('2026-12-02 10:00'));
        $ledger->restate('team1-c1', 'run2', $this->usd(20), $this->at('2026-12-02 11:00'));

        $replayed = new Ledger('USD', $grants, \array_reverse($ledger->entries()), $ledger->requested());

        $this->assertEquals($ledger->snapshot(), $replayed->snapshot());
        $this->assertSame(20, $replayed->booked('team1-c1')->micros);
    }

    public function testARepeatedGrantOrSettlementReturnsItsFirstOutcome(): void
    {
        $grants = [$this->grant('purchase', 50, '2026-12-03')];
        $ledger = new Ledger('USD');
        $ledger->restate('team1-c1', 'run1', $this->usd(30), $this->at('2026-12-02 10:00'));

        $first = $ledger->grant($grants[0]);
        $again = $ledger->grant($grants[0]);
        $restored = Ledger::restore($ledger->snapshot(), $grants, $ledger->entries(), $ledger->requested());

        $this->assertSame([[Kind::Grant, 'purchase', 50], [Kind::Settlement, 'purchase', -30], [Kind::Settlement, null, 30]], $this->kinds($first));
        $this->assertSame($this->kinds($first), $this->kinds($again));
        $this->assertSame($this->kinds($first), $this->kinds($restored->grant($grants[0])));

        $other = new Ledger('USD');
        $other->restate('team1-c1', 'run1', $this->usd(30), $this->at('2026-12-02 10:00'));
        $other->grant($this->grant('later', 50, '2026-12-05'));

        $settled = $other->settle($this->at('2026-12-06'));
        $this->assertSame($this->kinds($settled), $this->kinds($other->settle($this->at('2026-12-06'))));
    }

    public function testASettlementThatFoundNothingToSettleRepeatsAsNothingLiveAndRestored(): void
    {
        $grants = [$this->grant('later', 50, '2026-12-05')];
        $ledger = new Ledger('USD');
        $ledger->grant($grants[0]);

        $first = $ledger->settle($this->at('2026-12-06'));
        $ledger->restate('team1-c1', 'run1', $this->usd(30), $this->at('2026-12-02 10:00'));

        $restored = Ledger::restore($ledger->snapshot(), $grants, [], \array_intersect_key($ledger->requested(), ['settle:at:' . $this->at('2026-12-06')->format('U.v') => true]));
        $replayed = new Ledger('USD', $grants, $ledger->entries(), $ledger->requested());
        $again = $ledger->settle($this->at('2026-12-06'));

        $this->assertSame([], $first);
        $this->assertSame([], $again);
        $this->assertSame([], $restored->settle($this->at('2026-12-06')));
        $this->assertSame([], $replayed->settle($this->at('2026-12-06')));
        $this->assertSame(30, $ledger->arrears()->micros);
    }

    public function testNumericGrantAndStreamIdsGiveBackAndForfeitLikeAnyOther(): void
    {
        $grants = [
            $this->grant('1', 30, '2026-12-01', expires: '2026-12-02 12:00'),
            $this->grant('2', 100, '2026-12-01'),
        ];
        $ledger = new Ledger('USD');
        foreach ($grants as $grant) {
            $ledger->grant($grant);
        }
        $ledger->restate('7', '1', $this->usd(20), $this->at('2026-12-02 11:00'));
        $ledger->restate('7', '2', $this->usd(50), $this->at('2026-12-02 12:10'));
        $ledger->advance($this->at('2026-12-02 12:10'));
        $ledger->expire($this->at('2026-12-02 12:10'));

        $down = $ledger->restate('7', '3', $this->usd(10), $this->at('2026-12-02 13:00'));
        $snapshot = $ledger->snapshot();
        $restored = Ledger::restore($snapshot, $grants, $ledger->entries(), $ledger->requested());
        $replayed = new Ledger('USD', $grants, $ledger->entries(), $ledger->requested(), $snapshot->expiredThrough, $snapshot->drawnThrough);

        $this->assertSame([[Kind::Reinstate, '2', 30], [Kind::Reinstate, '1', 10], [Kind::Expiry, '1', -10]], $this->kinds($down->entries));
        $this->assertSame(10, $ledger->booked('7')->micros);
        $this->assertEquals($ledger->snapshot(), $restored->snapshot());
        $this->assertEquals($ledger->snapshot(), $replayed->snapshot());
        $this->assertSame([0, 100], [$ledger->remaining('1')->micros, $ledger->remaining('2')->micros]);
    }

    public function testALowerTargetReturnsToTheLastBurnedGrantFirstWhateverTheIdsSortAs(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('zz-promotion', 10, '2026-12-01', expires: '2026-12-02 12:00'));
        $ledger->grant($this->grant('aa-purchase', 100, '2026-12-01'));

        $up = $ledger->restate('team1-c1', 'run1', $this->usd(20), $this->at('2026-12-02 11:00'));
        $ledger->advance($this->at('2026-12-02 12:30'));
        $ledger->expire($this->at('2026-12-02 12:30'));

        $down = $ledger->restate('team1-c1', 'run2', $this->usd(10), $this->at('2026-12-02 13:00'));

        $this->assertSame([['zz-promotion', -10], ['aa-purchase', -10]], $this->moves($up->entries));
        $this->assertSame([[Kind::Reinstate, 'aa-purchase', 10]], $this->kinds($down->entries));
        $this->assertSame(0, $down->shortfall->micros);
        $this->assertSame(100, $ledger->remaining('aa-purchase')->micros);
    }

    public function testARunEarlierThanTheLastRunDrawnIsRefused(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 100, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(20), $this->at('2026-12-02 11:00'));
        $ledger->advance($this->at('2026-12-02 11:00'));

        $this->expectException(\LogicException::class);
        $ledger->restate('team1-c1', 'run0', $this->usd(30), $this->at('2026-12-02 10:00'));
    }

    public function testARestatedStreamIsGivenBackOnlyByRestatingIt(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', 10, '2026-12-01'));
        $ledger->restate('team1-c1', 'run1', $this->usd(30), $this->at('2026-12-02 10:00'));

        $operation = 'restate:team1-c1|run1';

        foreach ([
            fn (): \Utopia\Pay\Balance\Draw => $ledger->correct($operation, $this->usd(5), $this->at('2026-12-03')),
            fn (): \Utopia\Pay\Balance\Draw => $ledger->waive('w1', $operation, $this->usd(5), $this->at('2026-12-03')),
            fn (): \Utopia\Pay\Balance\Draw => $ledger->reinstate('r1', 'purchase', $this->usd(5), $this->at('2026-12-03'), $operation),
            fn (): \Utopia\Pay\Balance\Draw => $ledger->draw('restate:team1-c1|run9', $this->usd(5), product: null, at: $this->at('2026-12-03')),
        ] as $index => $operationCall) {
            try {
                $operationCall();
                $this->fail("Call {$index} changed a restated stream outside restate");
            } catch (\LogicException) {
            }
        }
        $this->assertSame(30, $ledger->booked('team1-c1')->micros);
        $this->assertSame(20, $ledger->arrears()->micros);
    }

    public function testARestoredLedgerRestatesFromItsSnapshotAndTheStreamsEntries(): void
    {
        $grants = [$this->grant('purchase', 50, '2026-12-01')];
        $ledger = new Ledger('USD');
        $ledger->grant($grants[0]);
        $ledger->restate('team1-c1', 'run1', $this->usd(80), $this->at('2026-12-02 10:00'));
        $ledger->restate('team1-c2', 'run1', $this->usd(5), $this->at('2026-12-02 10:00'));

        $context = \array_values(\array_filter(
            $ledger->entries(),
            static fn (Entry $entry): bool => \str_starts_with($entry->operation, 'restate:team1-c1|') || \str_starts_with((string) $entry->against, 'restate:team1-c1|'),
        ));
        $restored = Ledger::restore($ledger->snapshot(), $grants, $context);

        $this->assertSame(80, $restored->booked('team1-c1')->micros);
        $this->assertSame(5, $restored->booked('team1-c2')->micros);
        $live = $ledger->restate('team1-c1', 'run2', $this->usd(20), $this->at('2026-12-02 11:00'));
        $copy = $restored->restate('team1-c1', 'run2', $this->usd(20), $this->at('2026-12-02 11:00'));
        $this->assertSame($this->kinds($live->entries), $this->kinds($copy->entries));
        $this->assertEquals($ledger->snapshot(), $restored->snapshot());
    }

    private function grant(string $id, int $micros, string $granted, ?string $expires = null): Grant
    {
        return new Grant($id, Source::Purchase, $this->usd($micros), $this->at($granted), $expires === null ? null : $this->at($expires));
    }

    private function usd(int $micros): Amount
    {
        return new Amount($micros, 'USD');
    }

    private function at(string $when): \DateTimeImmutable
    {
        return new \DateTimeImmutable($when . (\str_contains($when, ' ') ? ':00Z' : 'T00:00:00Z'));
    }

    /**
     * @param list<Entry> $entries
     * @return list<array{?string, int}>
     */
    private function moves(array $entries): array
    {
        return \array_map(static fn (Entry $entry): array => [$entry->grantId, $entry->amount->micros], $entries);
    }

    /**
     * @param list<Entry> $entries
     * @return list<array{Kind, ?string, int}>
     */
    private function kinds(array $entries): array
    {
        return \array_map(static fn (Entry $entry): array => [$entry->kind, $entry->grantId, $entry->amount->micros], $entries);
    }
}
