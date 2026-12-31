<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

use Utopia\Pay\Balance\Entry\Kind;
use Utopia\Pay\Balance\Snapshot\Debt;
use Utopia\Pay\Balance\Snapshot\Holding;

final class Ledger
{
    private const array RESERVED = ['grant:', 'settle:', 'expire:', 'void:', 'reinstate:', 'waive:', 'correct:', 'restate:'];

    private const string RESTATE = 'restate:';

    /** @var array<string, Grant> */
    private array $grants = [];

    /** @var array<string, Entry> */
    private array $entries = [];

    /** @var array<string, list<Entry>> */
    private array $operations = [];

    /** @var array<string, int> */
    private array $remaining = [];

    /** @var array<string, int> */
    private array $expired = [];

    /** @var array<string, int> */
    private array $voided = [];

    /** @var array<string, int> */
    private array $owed = [];

    /** @var array<string, Debt> */
    private array $debts = [];

    private int $arrears = 0;

    /** @var array<string, int> */
    private array $booked = [];

    /** @var list<Entry> */
    private array $fresh = [];

    /** @var array<string, int> */
    private array $freshRequested = [];

    private Snapshot $baseline;

    /**
     * @param list<Grant> $grants
     * @param list<Entry> $entries
     * @param array<string, int> $requested
     */
    public function __construct(
        public readonly string $unit,
        array $grants = [],
        array $entries = [],
        private array $requested = [],
        private ?\DateTimeImmutable $expiredThrough = null,
        private ?\DateTimeImmutable $drawnThrough = null,
    ) {
        foreach ($grants as $grant) {
            $this->register($grant);
        }
        $this->commit($entries);
        foreach (\array_keys($this->requested) as $operation) {
            $this->operations[$operation] ??= [];
            $stream = $this->streamOf((string) $operation);
            if ($stream !== null) {
                $this->booked[$stream] ??= 0;
            }
        }
        $this->saved();
    }

    /**
     * @param list<Grant> $grants
     * @param list<Entry> $context
     * @param array<string, int> $requested
     */
    public static function restore(Snapshot $snapshot, array $grants, array $context = [], array $requested = []): self
    {
        $ledger = new self($snapshot->unit, $grants, [], $requested, $snapshot->expiredThrough, $snapshot->drawnThrough);

        foreach ($snapshot->holdings as $grantId => $holding) {
            $grantId = (string) $grantId;
            $grant = $ledger->grants[$grantId] ?? throw new \InvalidArgumentException("The snapshot holds grant {$grantId}, which was not given");
            if ($holding->remaining + $holding->expired + $holding->voided > $grant->amount->micros) {
                throw new \InvalidArgumentException("The snapshot holds, expires and voids more of grant {$grantId} than its amount");
            }
            if ($holding->voided + $holding->owed > $grant->amount->micros) {
                throw new \InvalidArgumentException("The snapshot voids and owes more of grant {$grantId} than its amount");
            }
            $ledger->remaining[$grantId] = $holding->remaining;
            $ledger->expired[$grantId] = $holding->expired;
            $ledger->voided[$grantId] = $holding->voided;
            $ledger->owed[$grantId] = $holding->owed;
            $ledger->operations['grant:' . $grantId] ??= [];
        }

        $arrears = Amount::zero($snapshot->unit);
        foreach ($snapshot->debts as $debt) {
            $arrears = $arrears->plus(new Amount($debt->micros, $snapshot->unit));
        }
        $ledger->arrears = $arrears->micros;
        $ledger->debts = $snapshot->debts;
        $ledger->booked = $snapshot->booked;

        foreach ($context as $entry) {
            $ledger->assertUnit($entry->amount);
            if (isset($ledger->entries[$entry->key])) {
                throw new \InvalidArgumentException("Entry {$entry->key} is recorded twice");
            }
            $ledger->assertShape($entry);
            $ledger->entries[$entry->key] = $entry;
            $ledger->operations[$entry->operation][] = $entry;
        }
        $ledger->saved();

        return $ledger;
    }

    public function snapshot(): Snapshot
    {
        $holdings = [];
        foreach (\array_keys($this->grants) as $grantId) {
            $grantId = (string) $grantId;
            if (isset($this->operations['grant:' . $grantId])) {
                $holdings[$grantId] = new Holding($this->remaining[$grantId], $this->expired[$grantId], $this->voided[$grantId], $this->owed[$grantId]);
            }
        }

        return new Snapshot($this->unit, $holdings, $this->debts, $this->expiredThrough, $this->drawnThrough, $this->booked);
    }

    public function changes(): Changes
    {
        $now = $this->snapshot();
        $holdings = [];
        foreach ($now->holdings as $grantId => $holding) {
            $before = $this->baseline->holdings[$grantId] ?? null;
            if ($before === null || !$before->equals($holding)) {
                $holdings[$grantId] = $holding;
            }
        }
        $debts = [];
        foreach ($now->debts as $debit => $debt) {
            $before = $this->baseline->debts[$debit] ?? null;
            if ($before === null || !$before->equals($debt)) {
                $debts[$debit] = $debt;
            }
        }
        foreach (\array_keys($this->baseline->debts) as $debit) {
            if (!isset($now->debts[$debit])) {
                $debts[$debit] = null;
            }
        }

        $booked = [];
        foreach ($now->booked as $stream => $micros) {
            if (($this->baseline->booked[$stream] ?? null) !== $micros) {
                $booked[$stream] = $micros;
            }
        }

        return new Changes($this->unit, $this->fresh, $this->freshRequested, $holdings, $debts, $now->expiredThrough, $now->drawnThrough, $booked);
    }

    public function saved(): void
    {
        $this->baseline = $this->snapshot();
        $this->fresh = [];
        $this->freshRequested = [];
    }

    /** @return array<string, int> */
    public function requested(): array
    {
        return $this->requested;
    }

    /** @return list<Entry> */
    public function grant(Grant $grant): array
    {
        return $this->atomically(function () use ($grant): array {
            $this->register($grant);
            $operation = 'grant:' . $grant->id;
            if (isset($this->operations[$operation])) {
                return [...$this->operations[$operation], ...($this->operations['settle:' . $operation] ?? [])];
            }

            return [
                ...$this->commit([new Entry($operation, Kind::Grant, $grant->amount, $grant->id, $grant->grantedAt)]),
                ...$this->settleAt('settle:' . $operation, $grant->grantedAt),
            ];
        });
    }

    public function draw(string $operation, Amount $amount, ?string $product, \DateTimeImmutable $at): Draw
    {
        $this->assertUnit($amount);
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException("Draw {$operation} cannot be negative");
        }
        $this->assertNotReserved($operation, 'a draw');

        if (isset($this->operations[$operation])) {
            return $this->repeat($operation, $amount);
        }
        $this->assertNotRequested($operation);

        foreach ($this->grants as $grantId => $grant) {
            if ($this->hasExpired($grant) && $grant->isActiveAt($at) && $grant->covers($product)) {
                throw new \LogicException("Draw {$operation} prices a window grant {$grantId} covered, but that grant has already expired; draw windows before expiring past them");
            }
        }

        $left = $amount;
        $entries = [];
        foreach ($this->burnOrder($product, $at) as $grant) {
            if ($left->isZero()) {
                break;
            }
            $taken = $left->min($this->remaining($grant->id));
            $entries[] = new Entry($operation, Kind::Debit, $taken->negate(), $grant->id, $at);
            $left = $left->minus($taken);
        }
        if ($left->isPositive()) {
            $entries[] = new Entry($operation, Kind::Arrears, $left->negate(), grantId: null, at: $at);
        }

        $this->commit($entries);
        $this->record($operation, $entries, $amount);

        return new Draw($entries, $left, repeated: false);
    }

    /** @return list<Entry> */
    public function settle(\DateTimeImmutable $at): array
    {
        return $this->atomically(fn (): array => $this->settleAt('settle:at:' . $at->format('U.v'), $at));
    }

    public function void(string $reference, string $grantId, Amount $amount, \DateTimeImmutable $at): Draw
    {
        $this->assertUnit($amount);
        if (!$amount->isPositive()) {
            throw new \InvalidArgumentException("Void {$reference} must be for a positive amount");
        }
        $operation = 'void:' . $reference;
        if (isset($this->operations[$operation])) {
            return $this->repeat($operation, $amount);
        }
        $this->assertNotRequested($operation);

        $grant = $this->grants[$grantId] ?? throw new \InvalidArgumentException("Unknown grant {$grantId}");
        $remaining = $this->remaining($grantId);
        $voidedBefore = new Amount($this->voided[$grantId], $this->unit);
        $owedBefore = new Amount($this->owed[$grantId], $this->unit);
        $room = $this->atLeastZero($grant->amount->minus($voidedBefore)->minus($owedBefore));
        $spent = $this->atLeastZero($grant->amount->minus($remaining)->minus(new Amount($this->expired[$grantId], $this->unit))->minus($voidedBefore)->minus($owedBefore));

        $voided = $amount->min($remaining)->min($room);
        $owed = $amount->minus($voided)->min($spent);

        $entries = [];
        if ($voided->isPositive()) {
            $entries[] = new Entry($operation, Kind::Void, $voided->negate(), $grantId, $at);
        }
        if ($owed->isPositive()) {
            $entries[] = new Entry($operation, Kind::Arrears, $owed->negate(), grantId: null, at: $at, against: $grantId);
        }
        $this->commit($entries);
        $this->record($operation, $entries, $amount);

        return new Draw($entries, $owed, repeated: false);
    }

    public function waive(string $reference, string $correcting, Amount $amount, \DateTimeImmutable $at): Draw
    {
        $this->assertUnit($amount);
        if (!$amount->isPositive()) {
            throw new \InvalidArgumentException("Waiver {$reference} must be for a positive amount");
        }
        $operation = 'waive:' . $reference;
        if (isset($this->operations[$operation])) {
            return $this->repeat($operation, $amount);
        }
        $this->assertNotRequested($operation);
        $this->assertNotRestated($correcting);
        if (isset($this->operations['correct:' . $correcting])) {
            throw new \LogicException("{$correcting} was already corrected; a correction is final for its debit");
        }

        $waived = $amount->min($this->owing($correcting));

        $entries = [];
        if ($waived->isPositive()) {
            $entries[] = new Entry($operation, Kind::Waive, $waived, grantId: null, at: $at, against: $correcting);
        }
        $this->commit($entries);
        $this->record($operation, $entries, $amount);

        return new Draw($entries, $amount->minus($waived), repeated: false);
    }

    public function reinstate(string $reference, string $grantId, Amount $amount, \DateTimeImmutable $at, string $debit): Draw
    {
        $this->assertUnit($amount);
        if (!$amount->isPositive()) {
            throw new \InvalidArgumentException("Reinstatement {$reference} must be for a positive amount");
        }
        $operation = 'reinstate:' . $reference;
        if (isset($this->operations[$operation])) {
            return $this->repeat($operation, $amount);
        }
        $this->assertNotRequested($operation);
        $this->assertCorrectable($debit);

        $grant = $this->grants[$grantId] ?? throw new \InvalidArgumentException("Unknown grant {$grantId}");
        $unreturned = $this->atLeastZero($this->paidBy($grantId, $debit)->minus($this->returnedTo($grantId, $debit)));
        $reinstated = $this->isClosedAt($grant, $at)
            ? Amount::zero($this->unit)
            : $amount->min($grant->amount->minus($this->remaining($grantId)))->min($unreturned);

        $entries = [];
        if ($reinstated->isPositive()) {
            $entries[] = new Entry($operation, Kind::Reinstate, $reinstated, $grantId, $at, against: $debit);
        }

        return $this->atomically(function () use ($operation, $entries, $amount, $reinstated, $at): Draw {
            $this->commit($entries);
            $this->record($operation, $entries, $amount);

            return new Draw([...$entries, ...$this->settleAt('settle:' . $operation, $at)], $amount->minus($reinstated), repeated: false);
        });
    }

    public function correct(string $debit, Amount $amount, \DateTimeImmutable $at): Draw
    {
        $this->assertUnit($amount);
        if (!$amount->isPositive()) {
            throw new \InvalidArgumentException("Correction of {$debit} must be for a positive amount");
        }
        $operation = 'correct:' . $debit;
        if (isset($this->operations[$operation])) {
            return $this->repeat($operation, $amount);
        }
        $this->assertNotRequested($operation);
        $this->assertCorrectable($debit);

        $charged = Amount::zero($this->unit);
        $drawn = [];
        foreach ($this->operations[$debit] as $entry) {
            if ($entry->kind === Kind::Debit || $entry->kind === Kind::Arrears) {
                $charged = $charged->minus($entry->amount);
            }
            if ($entry->kind === Kind::Debit) {
                $drawn[] = $entry;
            }
        }
        if ($amount->micros > $charged->micros) {
            throw new \InvalidArgumentException("Correction of {$debit} for {$amount->micros} is more than it charged");
        }

        \usort($drawn, fn (Entry $a, Entry $b): int => $this->burnsBefore($this->grantOf($b), $this->grantOf($a)));
        $settled = \array_values(\array_filter(
            $this->entries,
            static fn (Entry $entry): bool => $entry->kind === Kind::Settlement && $entry->grantId !== null && $entry->against === $debit,
        ));
        \usort($settled, fn (Entry $a, Entry $b): int => ((int) $b->at->format('Uv') <=> (int) $a->at->format('Uv'))
            ?: \strcmp($b->operation, $a->operation)
            ?: $this->burnsBefore($this->grantOf($b), $this->grantOf($a)));

        $owed = $this->atLeastZero($amount->minus($this->givenBack($debit, $operation)));
        $left = $owed;
        $entries = [];
        $waived = $left->min($this->owing($debit));
        if ($waived->isPositive()) {
            $entries[] = new Entry($operation, Kind::Waive, $waived, grantId: null, at: $at, against: $debit);
            $left = $left->minus($waived);
        }

        $payers = [];
        $returned = [];
        $earlier = [];
        foreach ([...$settled, ...$drawn] as $entry) {
            if ($left->isZero()) {
                break;
            }
            $grant = $this->grantOf($entry);
            $credited = $earlier[$grant->id] ?? $this->returnedTo($grant->id, $debit);
            $portion = $entry->amount->negate();
            $skipped = $portion->min($credited);
            $earlier[$grant->id] = $credited->minus($skipped);
            $portion = $portion->minus($skipped);
            if ($portion->isZero()) {
                continue;
            }
            $taken = $left->min($portion);
            $left = $left->minus($taken);
            if ($this->isClosedAt($grant, $at)) {
                continue;
            }
            if (!isset($returned[$grant->id])) {
                $payers[] = $grant;
            }
            $returned[$grant->id] = ($returned[$grant->id] ?? Amount::zero($this->unit))->plus($taken);
        }

        $given = $waived;
        foreach ($payers as $grant) {
            $reinstated = $returned[$grant->id];
            if ($reinstated->isPositive()) {
                $entries[] = new Entry($operation, Kind::Reinstate, $reinstated, $grant->id, $at, against: $debit);
                $given = $given->plus($reinstated);
            }
        }

        return $this->atomically(function () use ($operation, $entries, $amount, $owed, $given, $at): Draw {
            $this->commit($entries);
            $this->record($operation, $entries, $amount);

            return new Draw([...$entries, ...$this->settleAt('settle:' . $operation, $at)], $owed->minus($given), repeated: false);
        });
    }

    private function givenBack(string $debit, string $except): Amount
    {
        $given = Amount::zero($this->unit);
        foreach ($this->entries as $entry) {
            if (($entry->kind === Kind::Waive || $entry->kind === Kind::Reinstate) && $entry->against === $debit && $entry->operation !== $except) {
                $given = $given->plus($entry->amount);
            }
        }

        return $given;
    }

    public function restate(string $stream, string $key, Amount $target, \DateTimeImmutable $at): Draw
    {
        $this->assertUnit($target);
        if ($target->isNegative()) {
            throw new \InvalidArgumentException("Stream {$stream} cannot be restated below zero");
        }
        if ($stream === '' || $key === '' || \str_contains($stream, '|')) {
            throw new \InvalidArgumentException("'{$stream}' and '{$key}' cannot name a restatement: both are needed and the stream cannot hold '|'");
        }
        $operation = self::RESTATE . $stream . '|' . $key;
        if (isset($this->operations[$operation]) || isset($this->requested[$operation])) {
            return $this->repeat($operation, $target);
        }
        if ($this->drawnThrough !== null && $at < $this->drawnThrough) {
            throw new \LogicException("Restating {$stream} at " . $at->format(\DATE_RFC3339_EXTENDED) . ' is before the last run drawn, ' . $this->drawnThrough->format(\DATE_RFC3339_EXTENDED));
        }
        foreach ($this->grants as $grantId => $grant) {
            if ($this->hasExpired($grant) && $grant->isActiveAt($at) && $grant->covers(product: null)) {
                throw new \LogicException("Restating {$stream} at " . $at->format(\DATE_RFC3339_EXTENDED) . " falls in a window grant {$grantId} covered, but that grant has already expired; restate runs before expiring past them");
            }
        }

        $booked = $this->booked($stream);
        if ($target->micros >= $booked->micros) {
            return $this->restateUp($operation, $target, $target->minus($booked), $at);
        }

        return $this->restateDown($operation, self::RESTATE . $stream . '|', $target, $booked->minus($target), $at);
    }

    public function booked(string $stream): Amount
    {
        return new Amount($this->booked[$stream] ?? 0, $this->unit);
    }

    /** @return list<Entry> */
    public function expire(\DateTimeImmutable $at): array
    {
        if ($this->drawnThrough !== null && $at > $this->drawnThrough) {
            throw new \LogicException('Expiring through ' . $at->format(\DATE_RFC3339_EXTENDED) . ' would pass the last window drawn, ' . $this->drawnThrough->format(\DATE_RFC3339_EXTENDED) . '; draw those windows first');
        }

        return $this->atomically(function () use ($at): array {
            if ($this->expiredThrough === null || $at > $this->expiredThrough) {
                $this->expiredThrough = $at;
            }
            $entries = [];
            foreach ($this->grants as $grant) {
                $remaining = $this->remaining($grant->id);
                if ($grant->expiresAt !== null && $grant->expiresAt <= $at && $remaining->isPositive()) {
                    $entries[] = new Entry('expire:' . $grant->id, Kind::Expiry, $remaining->negate(), $grant->id, $grant->expiresAt);
                }
            }

            return $this->commit($entries);
        });
    }

    public function advance(\DateTimeImmutable $through): void
    {
        if ($this->drawnThrough !== null && $through < $this->drawnThrough) {
            throw new \LogicException('The last window drawn cannot move back from ' . $this->drawnThrough->format(\DATE_RFC3339_EXTENDED) . ' to ' . $through->format(\DATE_RFC3339_EXTENDED));
        }
        $this->drawnThrough = $through;
    }

    public function drawnThrough(): ?\DateTimeImmutable
    {
        return $this->drawnThrough;
    }

    public function expiredThrough(): ?\DateTimeImmutable
    {
        return $this->expiredThrough;
    }

    public function balance(): Amount
    {
        $balance = new Amount($this->arrears, $this->unit)->negate();
        foreach ($this->remaining as $micros) {
            $balance = $balance->plus(new Amount($micros, $this->unit));
        }

        return $balance;
    }

    public function remaining(string $grantId): Amount
    {
        if (!isset($this->remaining[$grantId])) {
            throw new \InvalidArgumentException("Unknown grant {$grantId}");
        }

        return new Amount($this->remaining[$grantId], $this->unit);
    }

    public function arrears(): Amount
    {
        return new Amount($this->arrears, $this->unit);
    }

    /** @return list<Entry> */
    public function entries(): array
    {
        return \array_values($this->entries);
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function atomically(\Closure $operation): mixed
    {
        $state = [$this->grants, $this->entries, $this->operations, $this->remaining, $this->expired, $this->voided, $this->owed, $this->debts, $this->arrears, $this->booked, $this->expiredThrough, $this->requested, $this->fresh, $this->freshRequested];
        try {
            return $operation();
        } catch (\Throwable $throwable) {
            [$this->grants, $this->entries, $this->operations, $this->remaining, $this->expired, $this->voided, $this->owed, $this->debts, $this->arrears, $this->booked, $this->expiredThrough, $this->requested, $this->fresh, $this->freshRequested] = $state;

            throw $throwable;
        }
    }

    private function restateUp(string $operation, Amount $target, Amount $left, \DateTimeImmutable $at): Draw
    {
        $entries = [];
        foreach ($this->burnOrder(product: null, at: $at) as $grant) {
            if ($left->isZero()) {
                break;
            }
            $taken = $left->min($this->remaining($grant->id));
            $entries[] = new Entry($operation, Kind::Debit, $taken->negate(), $grant->id, $at);
            $left = $left->minus($taken);
        }
        if ($left->isPositive()) {
            $entries[] = new Entry($operation, Kind::Arrears, $left->negate(), grantId: null, at: $at);
        }

        return $this->atomically(function () use ($operation, $entries, $target, $left): Draw {
            $this->commit($entries);
            $this->record($operation, $entries, $target);

            return new Draw($entries, $left, repeated: false);
        });
    }

    private function restateDown(string $operation, string $prefix, Amount $target, Amount $left, \DateTimeImmutable $at): Draw
    {
        $entries = [];
        $owing = \array_filter($this->debts, static fn (int|string $debit): bool => \str_starts_with((string) $debit, $prefix), \ARRAY_FILTER_USE_KEY);
        foreach (\array_reverse(\array_map(strval(...), \array_keys($owing))) as $debit) {
            if ($left->isZero()) {
                break;
            }
            $waived = $left->min($this->owing($debit));
            $entries[] = new Entry($operation, Kind::Waive, $waived, grantId: null, at: $at, against: $debit);
            $left = $left->minus($waived);
        }

        $payments = \array_values(\array_filter(
            $this->entries,
            static fn (Entry $entry): bool => $entry->grantId !== null && (
                ($entry->kind === Kind::Debit && \str_starts_with($entry->operation, $prefix))
                || ($entry->kind === Kind::Settlement && $entry->against !== null && \str_starts_with($entry->against, $prefix))
            ),
        ));
        \usort($payments, fn (Entry $a, Entry $b): int => ((int) $b->at->format('Uv') <=> (int) $a->at->format('Uv'))
            ?: $this->burnsBefore($this->grantOf($b), $this->grantOf($a))
            ?: \strcmp($b->key, $a->key));

        $earlier = [];
        $returned = [];
        $forfeited = [];
        foreach ($payments as $payment) {
            if ($left->isZero()) {
                break;
            }
            $grant = $this->grantOf($payment);
            $debit = $payment->kind === Kind::Debit ? $payment->operation : (string) $payment->against;
            $pair = $grant->id . '>' . $debit;
            $credited = $earlier[$pair] ?? $this->returnedTo($grant->id, $debit);
            $portion = $payment->amount->negate();
            $skipped = $portion->min($credited);
            $earlier[$pair] = $credited->minus($skipped);
            $taken = $left->min($portion->minus($skipped));
            if ($taken->isZero()) {
                continue;
            }
            $left = $left->minus($taken);
            $returned[$pair] = ($returned[$pair] ?? Amount::zero($this->unit))->plus($taken);
            if ($this->isClosedAt($grant, $at)) {
                $forfeited[$grant->id] = [$grant->id, ($forfeited[$grant->id][1] ?? Amount::zero($this->unit))->plus($taken)];
            }
        }
        if ($left->isPositive()) {
            throw new \LogicException("Restating {$operation} down to {$target->micros} finds {$left->micros} that nothing paid");
        }

        foreach ($returned as $pair => $amount) {
            [$grantId, $debit] = \explode('>', $pair, 2);
            $entries[] = new Entry($operation, Kind::Reinstate, $amount, $grantId, $at, against: $debit);
        }
        $lost = Amount::zero($this->unit);
        foreach ($forfeited as [$grantId, $amount]) {
            $entries[] = new Entry($operation, Kind::Expiry, $amount->negate(), $grantId, $at);
            $lost = $lost->plus($amount);
        }

        return $this->atomically(function () use ($operation, $entries, $target, $lost, $at): Draw {
            $this->commit($entries);
            $this->record($operation, $entries, $target);

            return new Draw([...$entries, ...$this->settleAt('settle:' . $operation, $at)], $lost, repeated: false);
        });
    }

    private function repeat(string $operation, Amount $amount): Draw
    {
        $entries = $this->operations[$operation] ?? [];
        if (\str_starts_with($operation, self::RESTATE)) {
            if (($this->requested[$operation] ?? null) !== $amount->micros) {
                throw new \InvalidArgumentException("Operation {$operation} was recorded for another target than {$amount->micros}");
            }
            $shortfall = Amount::zero($this->unit);
            foreach ($entries as $entry) {
                if ($entry->kind === Kind::Arrears || $entry->kind === Kind::Expiry) {
                    $shortfall = $shortfall->minus($entry->amount);
                }
            }
            $settled = $this->operations['settle:' . $operation] ?? [];

            return new Draw([...$entries, ...$settled], $shortfall, repeated: true);
        }
        $moved = Amount::zero($this->unit);
        $arrears = Amount::zero($this->unit);
        $reinstated = Amount::zero($this->unit);
        $waived = Amount::zero($this->unit);
        foreach ($entries as $entry) {
            $moved = $moved->minus($entry->amount);
            if ($entry->kind === Kind::Arrears) {
                $arrears = $arrears->minus($entry->amount);
            }
            if ($entry->kind === Kind::Reinstate) {
                $reinstated = $reinstated->plus($entry->amount);
            }
            if ($entry->kind === Kind::Waive) {
                $waived = $waived->plus($entry->amount);
            }
        }

        $partial = false;
        foreach (['void:', 'reinstate:', 'waive:', 'correct:'] as $prefix) {
            $partial = $partial || \str_starts_with($operation, $prefix);
        }
        $recorded = $this->requested[$operation] ?? ($partial ? null : $moved->micros);
        if ($recorded !== null ? $recorded !== $amount->micros : $reinstated->micros > $amount->micros || $moved->micros > $amount->micros) {
            throw new \InvalidArgumentException("Operation {$operation} was recorded for another amount than {$amount->micros}");
        }
        $shortfall = match (true) {
            \str_starts_with($operation, 'reinstate:') => $amount->minus($reinstated),
            \str_starts_with($operation, 'waive:') => $amount->minus($waived),
            \str_starts_with($operation, 'correct:') => $this->atLeastZero($amount->minus($this->givenBack(\substr($operation, \strlen('correct:')), $operation)))->minus($reinstated)->minus($waived),
            default => $arrears,
        };
        if (\str_starts_with($operation, 'reinstate:') || \str_starts_with($operation, 'correct:')) {
            $entries = [...$entries, ...($this->operations['settle:' . $operation] ?? [])];
        }

        return new Draw($entries, $shortfall, repeated: true);
    }

    /** @param list<Entry> $entries */
    private function record(string $operation, array $entries, Amount $requested): void
    {
        if ($entries === []) {
            $this->operations[$operation] = [];
        }
        $this->requested[$operation] = $requested->micros;
        $this->freshRequested[$operation] = $requested->micros;
        $stream = $this->streamOf($operation);
        if ($stream !== null) {
            $this->booked[$stream] ??= 0;
        }
    }

    private function streamOf(string $operation): ?string
    {
        if (!\str_starts_with($operation, self::RESTATE)) {
            return null;
        }

        return \substr($operation, \strlen(self::RESTATE), (int) \strpos($operation, '|') - \strlen(self::RESTATE));
    }

    private function assertNotRequested(string $operation): void
    {
        if (isset($this->requested[$operation])) {
            throw new \InvalidArgumentException("Operation {$operation} was already recorded");
        }
    }

    private function assertNotReserved(string $operation, string $what): void
    {
        foreach (self::RESERVED as $prefix) {
            if (\str_starts_with($operation, $prefix)) {
                throw new \InvalidArgumentException("'{$prefix}' operations are the ledger's own, not {$what}");
            }
        }
    }

    /** @return list<Entry> */
    private function settleAt(string $operation, \DateTimeImmutable $at): array
    {
        if (isset($this->operations[$operation])) {
            return $this->operations[$operation];
        }
        if ($this->arrears === 0) {
            $this->record($operation, [], Amount::zero($this->unit));

            return [];
        }

        $grants = $this->burnOrder(product: null, at: $at);
        $available = [];
        foreach ($grants as $grant) {
            $available[$grant->id] = $this->remaining($grant->id);
        }

        $payments = [];
        $settlements = [];
        $index = 0;
        foreach ($this->debts as $debit => $debt) {
            $debit = (string) $debit;
            $owed = new Amount($debt->micros, $this->unit);
            $paid = Amount::zero($this->unit);
            while ($owed->isPositive() && $index < \count($grants)) {
                $grant = $grants[$index];
                $taken = $owed->min($available[$grant->id]);
                if ($taken->isPositive()) {
                    $payments[] = new Entry($operation, Kind::Settlement, $taken->negate(), $grant->id, $at, against: $debit);
                    $available[$grant->id] = $available[$grant->id]->minus($taken);
                    $owed = $owed->minus($taken);
                    $paid = $paid->plus($taken);
                }
                if ($available[$grant->id]->isZero()) {
                    $index++;
                }
            }
            if ($paid->isPositive()) {
                $settlements[] = new Entry($operation, Kind::Settlement, $paid, grantId: null, at: $at, against: $debit);
            }
            if ($index >= \count($grants)) {
                break;
            }
        }

        if ($payments === []) {
            $this->record($operation, [], Amount::zero($this->unit));

            return [];
        }

        return $this->commit([...$payments, ...$settlements]);
    }

    /** @return list<Grant> */
    private function burnOrder(?string $product, \DateTimeImmutable $at): array
    {
        $eligible = \array_values(\array_filter(
            $this->grants,
            fn (Grant $grant): bool => $this->remaining[$grant->id] > 0 && $grant->isActiveAt($at) && $grant->covers($product),
        ));
        \usort($eligible, $this->burnsBefore(...));

        return $eligible;
    }

    private function burnsBefore(Grant $a, Grant $b): int
    {
        return ($a->priority <=> $b->priority)
            ?: (($a->scope === null) <=> ($b->scope === null))
            ?: (($a->expiresAt === null) <=> ($b->expiresAt === null))
            ?: ($a->expiresAt <=> $b->expiresAt)
            ?: ($a->source->burnRank() <=> $b->source->burnRank())
            ?: ($a->grantedAt <=> $b->grantedAt)
            ?: \strcmp($a->id, $b->id);
    }

    private function hasExpired(Grant $grant): bool
    {
        return $this->expired[$grant->id] > 0
            || ($grant->expiresAt !== null && $this->expiredThrough !== null && $grant->expiresAt <= $this->expiredThrough);
    }

    private function isClosedAt(Grant $grant, \DateTimeImmutable $at): bool
    {
        return $this->hasExpired($grant) || ($grant->expiresAt !== null && $grant->expiresAt <= $at);
    }

    private function grantOf(Entry $entry): Grant
    {
        return $this->grants[(string) $entry->grantId] ?? throw new \LogicException("Entry {$entry->key} names no grant");
    }

    private function assertNotRestated(string $debit): void
    {
        if (\str_starts_with($debit, self::RESTATE)) {
            throw new \LogicException("{$debit} belongs to a restated stream; only restating the stream gives it back");
        }
    }

    private function assertCorrectable(string $debit): void
    {
        $this->assertNotRestated($debit);
        $this->assertNotReserved($debit, 'a debit to give back');
        if (!isset($this->operations[$debit])) {
            throw new \InvalidArgumentException("Unknown debit {$debit}");
        }
        if (isset($this->operations['correct:' . $debit])) {
            throw new \LogicException("{$debit} was already corrected; a correction is final for its debit");
        }
    }

    private function paidBy(string $grantId, string $debit): Amount
    {
        $paid = Amount::zero($this->unit);
        foreach ($this->operations[$debit] ?? [] as $entry) {
            if ($entry->kind === Kind::Debit && $entry->grantId === $grantId) {
                $paid = $paid->minus($entry->amount);
            }
        }
        foreach ($this->entries as $entry) {
            if ($entry->kind === Kind::Settlement && $entry->grantId === $grantId && $entry->against === $debit) {
                $paid = $paid->minus($entry->amount);
            }
        }

        return $paid;
    }

    private function returnedTo(string $grantId, string $debit): Amount
    {
        $returned = Amount::zero($this->unit);
        foreach ($this->entries as $entry) {
            if ($entry->kind === Kind::Reinstate && $entry->grantId === $grantId && $entry->against === $debit) {
                $returned = $returned->plus($entry->amount);
            }
        }

        return $returned;
    }

    private function owing(string $debit): Amount
    {
        return new Amount(isset($this->debts[$debit]) ? $this->debts[$debit]->micros : 0, $this->unit);
    }

    private function atLeastZero(Amount $amount): Amount
    {
        return $amount->isNegative() ? Amount::zero($this->unit) : $amount;
    }

    private function register(Grant $grant): void
    {
        $this->assertUnit($grant->amount);
        if (isset($this->grants[$grant->id])) {
            if (!$this->grants[$grant->id]->hasSameTermsAs($grant)) {
                throw new \InvalidArgumentException("Grant {$grant->id} is already recorded with other terms");
            }

            return;
        }
        $this->grants[$grant->id] = $grant;
        $this->remaining[$grant->id] = 0;
        $this->expired[$grant->id] = 0;
        $this->voided[$grant->id] = 0;
        $this->owed[$grant->id] = 0;
    }

    /**
     * @param list<Entry> $entries
     * @return list<Entry>
     */
    private function commit(array $entries): array
    {
        $keys = [];
        $grantChanges = [];
        $arrearsChanges = [];
        $debtChanges = [];
        $since = [];
        $expired = [];
        $voided = [];
        $owed = [];

        foreach ($entries as $entry) {
            $this->assertUnit($entry->amount);
            if (isset($this->entries[$entry->key]) || isset($keys[$entry->key])) {
                throw new \InvalidArgumentException("Entry {$entry->key} is recorded twice");
            }
            $keys[$entry->key] = true;
            $this->assertShape($entry);

            if ($entry->grantId === null) {
                $arrearsChanges[] = $entry->amount->negate();
                $debit = $entry->kind === Kind::Arrears ? $entry->operation : (string) $entry->against;
                $debtChanges[$debit][] = $entry->amount->negate();
                if ($entry->kind === Kind::Arrears) {
                    $earliest = $since[$debit] ?? null;
                    $since[$debit] = $earliest !== null && (int) $earliest->format('Uv') <= (int) $entry->at->format('Uv') ? $earliest : $entry->at;
                    if ($entry->against !== null) {
                        $owed[$entry->against][] = $entry->amount->negate();
                    }
                }
            } else {
                $grantChanges[$entry->grantId][] = $entry->amount;
                if ($entry->kind === Kind::Expiry) {
                    $expired[$entry->grantId][] = $entry->amount->negate();
                }
                if ($entry->kind === Kind::Void) {
                    $voided[$entry->grantId][] = $entry->amount->negate();
                }
            }
        }

        $remaining = [];
        foreach ($this->remaining as $grantId => $micros) {
            $remaining[$grantId] = $this->accumulate(new Amount($micros, $this->unit), $grantChanges[$grantId] ?? []);
        }
        $arrears = $this->accumulate(new Amount($this->arrears, $this->unit), $arrearsChanges);

        foreach ($remaining as $grantId => $amount) {
            if ($amount->isNegative()) {
                throw new \InvalidArgumentException("These entries take grant {$grantId} below zero");
            }
            if ($amount->micros > $this->grants[$grantId]->amount->micros) {
                throw new \InvalidArgumentException("These entries take grant {$grantId} above its amount");
            }
        }
        if ($arrears->isNegative()) {
            throw new \InvalidArgumentException('These entries settle more arrears than are owed');
        }

        $debts = $this->debts;
        foreach ($debtChanges as $debit => $changes) {
            $debit = (string) $debit;
            $existing = $debts[$debit] ?? null;
            $total = $this->accumulate(new Amount($existing->micros ?? 0, $this->unit), $changes);
            if ($total->isNegative()) {
                throw new \InvalidArgumentException("These entries settle more of {$debit}'s arrears than it owes");
            }
            if ($total->isZero()) {
                unset($debts[$debit]);

                continue;
            }
            $first = $since[$debit] ?? null;
            $opened = match (true) {
                $existing === null => $first,
                $first === null => $existing->since,
                default => (int) $existing->since->format('Uv') <= (int) $first->format('Uv') ? $existing->since : $first,
            };
            if ($opened === null) {
                throw new \InvalidArgumentException("These entries leave {$debit} owing without the arrears that opened it");
            }
            $debts[$debit] = new Debt($total->micros, $opened);
        }

        $expired = $this->totals($this->expired, $expired);
        $voided = $this->totals($this->voided, $voided);
        $owed = $this->totals($this->owed, $owed);

        $booked = $this->booked;
        foreach ($entries as $entry) {
            $debit = match (true) {
                $entry->kind === Kind::Debit, $entry->kind === Kind::Arrears && $entry->against === null => $entry->operation,
                $entry->kind === Kind::Waive, $entry->kind === Kind::Reinstate => $entry->against,
                default => null,
            };
            $stream = $debit === null ? null : $this->streamOf($debit);
            if ($stream === null) {
                continue;
            }
            $booked[$stream] = ($booked[$stream] ?? 0) - $entry->amount->micros;
        }
        foreach ($booked as $stream => $micros) {
            if ($micros < 0) {
                throw new \InvalidArgumentException("These entries give {$stream} back more than it was charged");
            }
        }

        foreach ($entries as $entry) {
            $this->entries[$entry->key] = $entry;
            $this->operations[$entry->operation][] = $entry;
            $this->fresh[] = $entry;
        }
        $this->remaining = \array_map(static fn (Amount $amount): int => $amount->micros, $remaining);
        $this->arrears = $arrears->micros;
        $this->debts = Snapshot::ordered($debts);
        $this->expired = $expired;
        $this->voided = $voided;
        $this->owed = $owed;
        $this->booked = $booked;

        return $entries;
    }

    /**
     * @param array<string, int> $current
     * @param array<string, list<Amount>> $changes
     * @return array<string, int>
     */
    private function totals(array $current, array $changes): array
    {
        foreach ($changes as $grantId => $amounts) {
            $current[$grantId] = $this->accumulate(new Amount($current[$grantId] ?? 0, $this->unit), $amounts)->micros;
        }

        return $current;
    }

    /** @param list<Amount> $changes */
    private function accumulate(Amount $start, array $changes): Amount
    {
        $up = \array_values(\array_filter($changes, static fn (Amount $change): bool => $change->isPositive()));
        $down = \array_values(\array_filter($changes, static fn (Amount $change): bool => $change->isNegative()));

        $total = $start;
        while ($up !== [] || $down !== []) {
            $total = $total->plus(($down !== [] && ($up === [] || !$total->isNegative())) ? \array_pop($down) : \array_pop($up));
        }

        return $total;
    }

    private function assertShape(Entry $entry): void
    {
        $micros = $entry->amount->micros;
        $grant = $entry->grantId === null ? null : ($this->grants[$entry->grantId] ?? null);
        if ($entry->grantId !== null && $grant === null) {
            throw new \InvalidArgumentException("Entry {$entry->key} names unknown grant {$entry->grantId}");
        }

        $valid = match ($entry->kind) {
            Kind::Grant => $grant !== null && $entry->operation === 'grant:' . $grant->id && $micros === $grant->amount->micros,
            Kind::Debit, Kind::Expiry, Kind::Void => $grant !== null && $micros < 0,
            Kind::Reinstate => $grant !== null && $micros > 0,
            Kind::Waive => $grant === null && $micros > 0 && $entry->against !== null,
            Kind::Arrears => $grant === null && $micros < 0 && ($entry->against === null || isset($this->grants[$entry->against])),
            Kind::Settlement => $entry->against !== null && ($grant === null ? $micros > 0 : $micros < 0),
        };
        if (!$valid) {
            throw new \InvalidArgumentException("Entry {$entry->key} is not a valid {$entry->kind->value}");
        }
    }

    private function assertUnit(Amount $amount): void
    {
        if ($amount->unit !== $this->unit) {
            throw new \InvalidArgumentException("This ledger counts {$this->unit}, not {$amount->unit}");
        }
    }
}
