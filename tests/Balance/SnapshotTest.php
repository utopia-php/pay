<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Balance;

use PHPUnit\Framework\TestCase;
use Utopia\Pay\Balance\Amount;
use Utopia\Pay\Balance\Changes;
use Utopia\Pay\Balance\Draw;
use Utopia\Pay\Balance\Entry;
use Utopia\Pay\Balance\Entry\Kind;
use Utopia\Pay\Balance\Grant;
use Utopia\Pay\Balance\Grant\Source;
use Utopia\Pay\Balance\Ledger;
use Utopia\Pay\Balance\Snapshot;
use Utopia\Pay\Balance\Snapshot\Debt;
use Utopia\Pay\Balance\Snapshot\Holding;

final class SnapshotTest extends TestCase
{
    public function testASnapshotHoldsEachGrantsRemainderWhatLeftItAndEachDebtsOpenArrears(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('promotion', Source::Promotion, 30, '2026-12-01', expires: '2026-12-05'));
        $ledger->grant($this->grant('purchase', Source::Purchase, 50, '2026-12-01'));
        $ledger->draw('debit:team:w1', $this->usd(20), product: null, at: $this->at('2026-12-02'));
        $ledger->advance($this->at('2026-12-06'));
        $ledger->expire($this->at('2026-12-06'));
        $ledger->draw('debit:team:w2', $this->usd(45), product: null, at: $this->at('2026-12-06'));
        $ledger->void('refund1', 'purchase', $this->usd(50), $this->at('2026-12-07'));

        $snapshot = $ledger->snapshot();

        $this->assertEquals(
            ['promotion' => new Holding(remaining: 0, expired: 10), 'purchase' => new Holding(remaining: 0, voided: 5, owed: 45)],
            $snapshot->holdings,
        );
        $this->assertSame(['void:refund1'], \array_map(strval(...), \array_keys($snapshot->debts)));
        $this->assertSame(45, $snapshot->debts['void:refund1']->micros);
        $this->assertEquals($this->at('2026-12-06'), $snapshot->expiredThrough);
        $this->assertEquals($this->at('2026-12-06'), $snapshot->drawnThrough);
    }

    public function testALedgerRestoredFromItsSnapshotStillRefusesAWindowAnExpiredGrantCovered(): void
    {
        $grants = [
            $this->grant('promotion', Source::Promotion, 10, '2026-12-01', expires: '2026-12-15'),
            $this->grant('purchase', Source::Purchase, 50, '2026-12-01'),
        ];
        $ledger = new Ledger('USD');
        foreach ($grants as $grant) {
            $ledger->grant($grant);
        }
        $ledger->draw('debit:team:w13', $this->usd(10), product: null, at: $this->at('2026-12-13'));
        $ledger->advance($this->at('2026-12-16'));
        $this->assertSame([], $ledger->expire($this->at('2026-12-16')));

        $restored = Ledger::restore($ledger->snapshot(), $grants);

        $this->expectException(\LogicException::class);
        $restored->draw('debit:team:w12', $this->usd(5), product: null, at: $this->at('2026-12-12'));
    }

    public function testARestoredLedgerNeedsOnlyTheEntriesOfTheOperationsItIsAskedToRepeatOrCorrect(): void
    {
        $grants = [$this->grant('purchase', Source::Purchase, 50, '2026-12-01')];
        $ledger = new Ledger('USD');
        $ledger->grant($grants[0]);
        $ledger->draw('debit:team:w1', $this->usd(30), product: null, at: $this->at('2026-12-02'));
        $ledger->draw('debit:team:w2', $this->usd(30), product: null, at: $this->at('2026-12-03'));

        $snapshot = $ledger->snapshot();
        $context = \array_values(\array_filter($ledger->entries(), static fn (Entry $entry): bool => $entry->operation === 'debit:team:w1' || $entry->against === 'debit:team:w1'));
        $requested = \array_intersect_key($ledger->requested(), ['debit:team:w1' => true]);

        $restored = Ledger::restore($snapshot, $grants, $context, $requested);

        $this->assertTrue($restored->draw('debit:team:w1', $this->usd(30), product: null, at: $this->at('2026-12-02'))->repeated);
        $this->assertSame(
            $this->outcome(static fn (): Draw => $ledger->correct('debit:team:w1', new Amount(25, 'USD'), new \DateTimeImmutable('2026-12-04T00:00:00Z'))),
            $this->outcome(static fn (): Draw => $restored->correct('debit:team:w1', new Amount(25, 'USD'), new \DateTimeImmutable('2026-12-04T00:00:00Z'))),
        );
        $this->assertEquals($ledger->snapshot(), $restored->snapshot());
    }

    public function testRestoringRefusesASnapshotThatDoesNotFitItsGrants(): void
    {
        $grant = $this->grant('purchase', Source::Purchase, 50, '2026-12-01');

        foreach ([
            'unknown grant' => new Snapshot('USD', ['other' => new Holding(1)]),
            'more than the grant' => new Snapshot('USD', ['purchase' => new Holding(51)]),
            'remaining and voided beyond the grant' => new Snapshot('USD', ['purchase' => new Holding(remaining: 50, voided: 50)]),
            'remaining and expired beyond the grant' => new Snapshot('USD', ['purchase' => new Holding(remaining: 30, expired: 21)]),
            'voided and owed beyond the grant' => new Snapshot('USD', ['purchase' => new Holding(remaining: 0, voided: 30, owed: 21)]),
            'another unit' => new Snapshot('EUR', ['purchase' => new Holding(1)]),
        ] as $case => $snapshot) {
            try {
                Ledger::restore($snapshot, [$grant]);
                $this->fail("Restored a snapshot with {$case}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $reachable = new Snapshot('USD', ['purchase' => new Holding(remaining: 50, owed: 50)]);
        $this->assertEquals($reachable, Ledger::restore($reachable, [$grant])->snapshot());
    }

    public function testChangesHoldExactlyWhatAnOperationWroteSoAppliedToTheLastSnapshotTheyGiveTheNextOne(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 20, '2026-12-01'));
        $ledger->grant($this->grant('other', Source::Purchase, 20, '2026-12-02'));
        $ledger->draw('debit:team:w1', $this->usd(50), product: null, at: $this->at('2026-12-03'));

        $before = $ledger->snapshot();
        $ledger->saved();

        $ledger->grant($this->grant('topUp', Source::AutoPurchase, 4, '2026-12-04'));
        $ledger->advance($this->at('2026-12-04'));

        $changes = $ledger->changes();

        $this->assertSame(['grant:topUp:topUp', 'settle:grant:topUp:topUp>debit:team:w1', 'settle:grant:topUp:settlement>debit:team:w1'], \array_map(static fn (Entry $entry): string => $entry->key, $changes->entries));
        $this->assertEquals(['topUp' => new Holding(0)], $changes->holdings);
        $this->assertEquals(['debit:team:w1' => new Debt(6, $this->at('2026-12-03'))], $changes->debts);
        $this->assertEquals($ledger->snapshot(), $before->apply($changes));

        $ledger->saved();
        $ledger->grant($this->grant('large', Source::Purchase, 10, '2026-12-05'));

        $this->assertEquals(['debit:team:w1' => null], $ledger->changes()->debts);
        $this->assertSame([], $ledger->snapshot()->debts);
    }

    public function testARefusedOperationLeavesNoChanges(): void
    {
        $ledger = new Ledger('USD');
        $ledger->grant($this->grant('purchase', Source::Purchase, 20, '2026-12-01'));
        $ledger->saved();

        try {
            $ledger->grant($this->grant('purchase', Source::Purchase, 30, '2026-12-01'));
            $this->fail('Granted again with other terms');
        } catch (\InvalidArgumentException) {
            $changes = $ledger->changes();
            $this->assertSame([], $changes->entries);
            $this->assertSame([], $changes->holdings);
        }
    }

    public function testRandomOperationSequencesGiveTheSameOutcomesLiveReplayedAndRestored(): void
    {
        for ($seed = 1; $seed <= 200; $seed++) {
            \mt_srand($seed);
            $this->runSequence($seed, $this->sequence(45));
        }
    }

    /** @param list<Step> $steps */
    private function runSequence(int $seed, array $steps): void
    {
        $live = new Ledger('USD');
        $checkpoint = \mt_rand(0, \count($steps) - 1);
        $granted = [];
        $copies = [];
        $firsts = [];
        $attributed = [];
        $targets = [];

        foreach ($steps as $index => $step) {
            if ($index === $checkpoint) {
                $live->saved();
                $refs = [];
                foreach (\array_slice($steps, $index) as $later) {
                    foreach ($later->refs() as $ref) {
                        $refs[$ref] = true;
                    }
                }
                $streams = \array_values(\array_filter(\array_map(strval(...), \array_keys($refs)), static fn (string $ref): bool => \str_ends_with($ref, '|')));
                $inStream = (static fn (?string $operation): bool => array_any($streams, fn (string $stream): bool => $operation !== null && \str_starts_with($operation, $stream)));
                $context = \array_values(\array_filter($live->entries(), static fn (Entry $entry): bool => isset($refs[$entry->operation]) || ($entry->against !== null && isset($refs[$entry->against])) || $inStream($entry->operation) || $inStream($entry->against)));
                $snapshot = $live->snapshot();
                $copies = [
                    'replayed' => new Ledger('USD', \array_values($granted), $live->entries(), $live->requested(), $snapshot->expiredThrough, $snapshot->drawnThrough),
                    'shuffled' => new Ledger('USD', \array_values($granted), $this->shuffled($live->entries()), $live->requested(), $snapshot->expiredThrough, $snapshot->drawnThrough),
                    'restored' => Ledger::restore($snapshot, \array_values($granted), $context, \array_intersect_key($live->requested(), $refs)),
                ];
                foreach ($copies as $name => $copy) {
                    $this->assertEquals($snapshot, $copy->snapshot(), "seed {$seed}: {$name} at the checkpoint");
                }
            }

            if ($step->kind === 'reinstate') {
                $attributed['reinstate:' . $step->name] = $step->debit;
            }
            $before = $live->snapshot();
            $raw = null;
            $outcome = $this->outcome(static function () use ($step, $live, &$raw): Draw|array|null {
                return $raw = $step->run($live);
            });
            if ($step->kind === 'restate' && $raw instanceof Draw && !$raw->repeated) {
                $this->assertReturnsFollowReverseBurnOrder($live, $raw, "seed {$seed} step {$index}");
            }
            if ($step->grant !== null && $outcome[0] === 'ok') {
                $granted[$step->grant->id] = $step->grant;
            }
            $key = "{$step->kind}|{$step->name}|{$step->target}|{$step->micros}";
            if ($outcome[2]) {
                $this->assertSame($firsts[$key] ?? null, $outcome[3], "seed {$seed} step {$index}: a repeated {$step->kind} returns its first outcome");
            } elseif ($outcome[3] !== null) {
                $firsts[$key] ??= $outcome[3];
            }
            if ($step->kind === 'restate' && $outcome[0] === 'ok' && !$outcome[2]) {
                $targets[$step->target] = $step->micros;
            }
            foreach ($targets as $stream => $target) {
                $this->assertSame($target, $live->booked((string) $stream)->micros, "seed {$seed} step {$index}: {$stream} is booked at its last target");
            }
            $this->assertNothingGivenBackBeyondWhatWasCharged($live, $attributed, "seed {$seed} step {$index} ({$step->kind})");
            $changes = $live->changes();
            $this->assertEquals($live->snapshot(), $before->apply($changes), "seed {$seed} step {$index}: changes from {$step->kind}");

            foreach ($copies as $name => $copy) {
                $label = "seed {$seed} step {$index} ({$step->kind} {$step->name}{$step->target}): {$name}";
                $copied = $this->outcome(static fn (): Draw|array|null => $step->run($copy));
                if ($name === 'shuffled') {
                    $this->assertSame($this->unordered($outcome), $this->unordered($copied), $label);
                } else {
                    $this->assertSame($outcome, $copied, $label);
                }
                $this->assertEquals($live->snapshot(), $copy->snapshot(), $label);
                $this->assertSame($this->changed($changes), $this->changed($copy->changes()), $label);
                $copy->saved();
            }
            $live->saved();
        }
    }

    /** @return list<Step> */
    private function sequence(int $length): array
    {
        $steps = [];
        $hour = 0;
        $drawnThrough = 0;
        $grants = [];
        $draws = [];
        for ($i = 0; $i < $length; $i++) {
            $hour += \mt_rand(0, 3);
            $roll = \mt_rand(1, 100);
            $grantId = $grants === [] ? 'g0' : $grants[\array_rand($grants)];
            $debit = $draws === [] ? 'd0' : $draws[\array_rand($draws)];
            $step = match (true) {
                $roll <= 16 => $this->grantStep(\count($grants), $hour),
                $roll <= 38 => new Step('draw', 'd' . $i, \mt_rand(0, 50), [null, 'ai', 'storage'][\mt_rand(0, 2)], hour: $hour - (\mt_rand(1, 10) === 1 ? \mt_rand(1, 30) : 0)),
                $roll <= 43 => new Step('settle', hour: $hour),
                $roll <= 51 => new Step('advance', hour: $hour - (\mt_rand(1, 8) === 1 ? 5 : 0)),
                $roll <= 57 => new Step('expire', hour: \mt_rand(1, 6) === 1 ? $hour + 1 : $drawnThrough - \mt_rand(0, 2)),
                $roll <= 62 => new Step('void', 'r' . $i, \mt_rand(1, 60), target: $grantId, hour: $hour),
                $roll <= 66 => new Step('waive', 'w' . $i, \mt_rand(1, 30), target: $debit, hour: $hour),
                $roll <= 70 => new Step('reinstate', 'i' . $i, \mt_rand(1, 30), target: $grantId, hour: $hour, debit: $debit),
                $roll <= 77 => new Step('correct', micros: \mt_rand(1, 20), target: \mt_rand(1, 10) === 1 ? 'never' : $debit, hour: $hour),
                $roll <= 93 => new Step('restate', 'k' . $i, \mt_rand(0, 80), target: ['s0', '1'][\mt_rand(0, 1)], hour: $hour - (\mt_rand(1, 10) === 1 ? 5 : 0)),
                default => $steps === [] ? new Step('settle', hour: $hour) : $this->repeat($steps[\array_rand($steps)]),
            };
            if ($step->kind === 'advance') {
                $drawnThrough = \max($drawnThrough, $step->hour);
            }
            if ($step->grant !== null) {
                $grants[] = $step->grant->id;
            }
            if ($step->kind === 'draw') {
                $draws[] = $step->name;
            }
            if ($step->kind === 'restate' && \mt_rand(1, 3) === 1) {
                $draws[] = 'restate:' . $step->target . '|' . $step->name;
            }
            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * @param array{0: string, 1: mixed, 2: bool, 3: mixed} $outcome
     * @return array{0: string, 1: mixed, 2: bool, 3: mixed}
     */
    private function unordered(array $outcome): array
    {
        $sort = static function (mixed $entries): mixed {
            if (!\is_array($entries)) {
                return $entries;
            }
            \usort($entries, static fn (mixed $a, mixed $b): int => \strcmp(\json_encode($a, JSON_THROW_ON_ERROR), \json_encode($b, JSON_THROW_ON_ERROR)));

            return $entries;
        };
        if ($outcome[0] !== 'ok' || !\is_array($outcome[1])) {
            return $outcome;
        }
        $outcome[1] = \array_key_exists(2, $outcome[1]) && \is_bool($outcome[1][2]) ? [$sort($outcome[1][0]), $outcome[1][1], $outcome[1][2]] : $sort($outcome[1]);
        if (\is_array($outcome[3])) {
            $outcome[3] = [$sort($outcome[3][0]), $outcome[3][1]];
        }

        return $outcome;
    }

    /**
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    private function shuffled(array $entries): array
    {
        for ($i = \count($entries) - 1; $i > 0; $i--) {
            $j = \mt_rand(0, $i);
            [$entries[$i], $entries[$j]] = [$entries[$j], $entries[$i]];
        }

        return \array_values($entries);
    }

    private function grantStep(int $count, int $hour): Step
    {
        $granted = \max(0, $hour + (\mt_rand(1, 5) === 1 ? \mt_rand(1, 12) : -\mt_rand(0, 2)));
        $start = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $expires = \mt_rand(0, 1) === 0 ? null : $start->modify('+' . ($granted + \mt_rand(1, 48)) . ' hours');

        return new Step('grant', hour: $hour, grant: new Grant(
            $count % 2 === 0 ? (string) $count : 'g' . $count,
            Source::cases()[\mt_rand(0, \count(Source::cases()) - 1)],
            new Amount(\mt_rand(1, 60), 'USD'),
            $start->modify("+{$granted} hours"),
            $expires,
            [null, null, null, null, 'ai', 'storage'][\mt_rand(0, 5)],
            \mt_rand(1, 10) === 1 ? -1 : 0,
        ));
    }

    private function repeat(Step $step): Step
    {
        return \mt_rand(1, 4) === 1 && $step->kind !== 'grant' ? $step->withMicros($step->micros + 1) : $step;
    }

    /**
     * @param \Closure(): (Draw|list<Entry>|null) $operation
     * @return array{0: string, 1: mixed, 2: bool, 3: ?array{0: list<array<int, mixed>>, 1: int}}
     */
    private function outcome(\Closure $operation): array
    {
        try {
            $result = $operation();
        } catch (\LogicException|\OverflowException $exception) {
            return ['refused', $exception::class, false, null];
        }
        if ($result instanceof Draw) {
            $entries = $this->normalise($result->entries);

            return ['ok', [$entries, $result->shortfall->micros, $result->repeated], $result->repeated, [$entries, $result->shortfall->micros]];
        }

        return ['ok', $result === null ? null : $this->normalise($result), false, null];
    }

    /** @return array{0: list<array<int, mixed>>, 1: array<string, int>, 2: array<string, mixed>, 3: array<string, mixed>, 4: ?string, 5: ?string} */
    private function changed(Changes $changes): array
    {
        return [
            $this->normalise($changes->entries),
            $changes->requested,
            \array_map(static fn (Holding $holding): array => [$holding->remaining, $holding->expired, $holding->voided, $holding->owed], $changes->holdings),
            \array_map(static fn (?Debt $debt): ?array => $debt === null ? null : [$debt->micros, $debt->since->format('U.u')], $changes->debts),
            $changes->expiredThrough?->format('U.u'),
            $changes->drawnThrough?->format('U.u'),
        ];
    }

    private function assertReturnsFollowReverseBurnOrder(Ledger $ledger, Draw $draw, string $label): void
    {
        $sources = [];
        foreach ($draw->entries as $entry) {
            if ($entry->kind === Kind::Reinstate && $entry->against !== null) {
                $sources[$entry->against][] = (string) $entry->grantId;
            }
        }
        foreach ($sources as $source => $grants) {
            $debits = [];
            $returned = [];
            $settled = false;
            foreach ($ledger->entries() as $entry) {
                if ($entry->operation === $source && $entry->kind === Kind::Debit) {
                    $debits[] = [(string) $entry->grantId, -$entry->amount->micros];
                }
                if ($entry->against === $source && $entry->kind === Kind::Settlement && $entry->grantId !== null) {
                    $settled = true;
                }
                if ($entry->against === $source && $entry->kind === Kind::Reinstate) {
                    $returned[(string) $entry->grantId] = ($returned[(string) $entry->grantId] ?? 0) + $entry->amount->micros;
                }
            }
            if ($settled) {
                continue;
            }
            $first = null;
            foreach ($debits as $position => [$grantId]) {
                if (\in_array($grantId, $grants, strict: true)) {
                    $first ??= $position;
                }
            }
            foreach (\array_slice($debits, (int) $first + 1) as [$grantId, $paid]) {
                $this->assertSame($paid, $returned[$grantId] ?? 0, "{$label}: {$source} returned to an earlier-burned grant before {$grantId}, which burned later");
            }
        }
    }

    /** @param array<string, string> $attributed */
    private function assertNothingGivenBackBeyondWhatWasCharged(Ledger $ledger, array $attributed, string $label): void
    {
        $charged = [];
        $paid = [];
        $given = [];
        $returned = [];
        $givenBy = [];
        foreach ($ledger->entries() as $entry) {
            $micros = $entry->amount->micros;
            $against = $entry->kind === Kind::Reinstate ? $entry->against ?? $attributed[$entry->operation] ?? null : $entry->against;
            if ($entry->kind === Kind::Debit || ($entry->kind === Kind::Arrears && $entry->against === null)) {
                $charged[$entry->operation] = ($charged[$entry->operation] ?? 0) - $micros;
            }
            if ($entry->kind === Kind::Debit) {
                $paid[$entry->operation . '>' . $entry->grantId] = ($paid[$entry->operation . '>' . $entry->grantId] ?? 0) - $micros;
            }
            if ($entry->kind === Kind::Settlement && $entry->grantId !== null) {
                $paid[$entry->against . '>' . $entry->grantId] = ($paid[$entry->against . '>' . $entry->grantId] ?? 0) - $micros;
            }
            if (($entry->kind === Kind::Waive || $entry->kind === Kind::Reinstate) && $against !== null) {
                $given[$against] = ($given[$against] ?? 0) + $micros;
                $givenBy[$against][$entry->operation] = ($givenBy[$against][$entry->operation] ?? 0) + $micros;
            }
            if ($entry->kind === Kind::Reinstate && $against !== null) {
                $returned[$against . '>' . $entry->grantId] = ($returned[$against . '>' . $entry->grantId] ?? 0) + $micros;
            }
        }
        foreach ($given as $debit => $micros) {
            $this->assertLessThanOrEqual($charged[$debit] ?? 0, $micros, "{$label}: given back for {$debit}");
        }
        foreach ($returned as $pair => $micros) {
            $this->assertLessThanOrEqual($paid[$pair] ?? 0, $micros, "{$label}: returned for {$pair}");
        }
        $requested = $ledger->requested();
        foreach ($givenBy as $debit => $operations) {
            $correction = 'correct:' . $debit;
            if (!isset($operations[$correction], $requested[$correction])) {
                continue;
            }
            $others = \array_sum($operations) - $operations[$correction];
            $this->assertLessThanOrEqual(\max(0, $requested[$correction] - $others), $operations[$correction], "{$label}: a correction of {$debit} gives back past its amount less what was already given");
        }
    }

    /**
     * @param list<Entry> $entries
     * @return list<array<int, mixed>>
     */
    private function normalise(array $entries): array
    {
        return \array_map(static fn (Entry $entry): array => [$entry->key, $entry->kind->value, $entry->amount->micros, $entry->grantId, $entry->against, $entry->at->format('U.u')], $entries);
    }

    private function grant(string $id, Source $source, int $micros, string $granted, ?string $expires = null): Grant
    {
        return new Grant($id, $source, $this->usd($micros), $this->at($granted), $expires === null ? null : $this->at($expires));
    }

    private function usd(int $micros): Amount
    {
        return new Amount($micros, 'USD');
    }

    private function at(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date . 'T00:00:00Z');
    }
}
