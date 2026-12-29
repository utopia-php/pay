<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

use Utopia\Pay\Balance\Entry\Kind;

final class Ledger
{
    private const array RESERVED = ['grant:', 'settle:', 'expire:', 'void:', 'reinstate:', 'waive:'];

    /** @var array<string, Grant> */
    private array $grants = [];

    /** @var array<string, Entry> */
    private array $entries = [];

    /** @var array<string, list<Entry>> */
    private array $operations = [];

    /** @var array<string, int> */
    private array $remaining = [];

    /** @var array<string, true> */
    private array $expired = [];

    private int $arrears = 0;

    private ?\DateTimeImmutable $expiredThrough = null;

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
    ) {
        foreach ($grants as $grant) {
            $this->register($grant);
        }
        $this->commit($entries);
        foreach (\array_keys($this->requested) as $operation) {
            $this->operations[$operation] ??= [];
        }
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function atomically(\Closure $operation): mixed
    {
        $state = [$this->grants, $this->entries, $this->operations, $this->remaining, $this->expired, $this->arrears, $this->expiredThrough, $this->requested];
        try {
            return $operation();
        } catch (\Throwable $throwable) {
            [$this->grants, $this->entries, $this->operations, $this->remaining, $this->expired, $this->arrears, $this->expiredThrough, $this->requested] = $state;

            throw $throwable;
        }
    }

    /** @return array<string, int> */
    public function requested(): array
    {
        return $this->requested;
    }

    /** @return list<Entry> */
    public function grant(Grant $grant): array
    {
        $this->register($grant);
        $operation = 'grant:' . $grant->id;
        if (isset($this->operations[$operation])) {
            return [];
        }

        return $this->atomically(fn (): array => [
            ...$this->commit([new Entry($operation, Kind::Grant, $grant->amount, $grant->id, $grant->grantedAt)]),
            ...$this->settleAt('settle:' . $operation, $grant->grantedAt),
        ]);
    }

    public function draw(string $operation, Amount $amount, ?string $product, \DateTimeImmutable $at): Draw
    {
        $this->assertUnit($amount);
        if ($amount->isNegative()) {
            throw new \InvalidArgumentException("Draw {$operation} cannot be negative");
        }
        foreach (self::RESERVED as $prefix) {
            if (\str_starts_with($operation, $prefix)) {
                throw new \InvalidArgumentException("'{$prefix}' operations are the ledger's own, not a draw");
            }
        }

        if (isset($this->operations[$operation])) {
            return $this->repeat($operation, $amount);
        }
        $this->assertNotRequested($operation);

        foreach ($this->grants as $grantId => $grant) {
            $expired = isset($this->expired[$grantId])
                || ($grant->expiresAt !== null && $this->expiredThrough !== null && $grant->expiresAt <= $this->expiredThrough);
            if ($expired && $grant->isActiveAt($at) && $grant->covers($product)) {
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
        return $this->settleAt('settle:at:' . $at->format('U.v'), $at);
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
        $gone = Amount::zero($this->unit);
        foreach ($this->entries as $entry) {
            if ($entry->grantId === $grantId && \in_array($entry->kind, [Kind::Expiry, Kind::Void], strict: true)) {
                $gone = $gone->minus($entry->amount);
            }
        }
        $spent = $grant->amount->minus($remaining)->minus($gone);
        $voided = $amount->min($remaining);
        $owed = $amount->minus($voided)->min($spent->isNegative() ? Amount::zero($this->unit) : $spent);

        $entries = [];
        if ($voided->isPositive()) {
            $entries[] = new Entry($operation, Kind::Void, $voided->negate(), $grantId, $at);
        }
        if ($owed->isPositive()) {
            $entries[] = new Entry($operation, Kind::Arrears, $owed->negate(), grantId: null, at: $at);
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

        $waived = $amount->min(new Amount($this->outstandingArrears()[$correcting] ?? 0, $this->unit));

        $entries = [];
        if ($waived->isPositive()) {
            $entries[] = new Entry($operation, Kind::Waive, $waived, grantId: null, at: $at, against: $correcting);
        }
        $this->commit($entries);
        $this->record($operation, $entries, $amount);

        return new Draw($entries, $amount->minus($waived), repeated: false);
    }

    public function reinstate(string $reference, string $grantId, Amount $amount, \DateTimeImmutable $at): Draw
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

        $grant = $this->grants[$grantId] ?? throw new \InvalidArgumentException("Unknown grant {$grantId}");
        $expired = isset($this->expired[$grantId])
            || ($grant->expiresAt !== null && ($grant->expiresAt <= $at || ($this->expiredThrough !== null && $grant->expiresAt <= $this->expiredThrough)));
        $reinstated = $expired ? Amount::zero($this->unit) : $amount->min($grant->amount->minus($this->remaining($grantId)));

        $entries = [];
        if ($reinstated->isPositive()) {
            $entries[] = new Entry($operation, Kind::Reinstate, $reinstated, $grantId, $at);
        }
        return $this->atomically(function () use ($operation, $entries, $amount, $reinstated, $at): Draw {
            $this->commit($entries);
            $this->record($operation, $entries, $amount);

            return new Draw([...$entries, ...$this->settleAt('settle:' . $operation, $at)], $amount->minus($reinstated), repeated: false);
        });
    }

    /** @return list<Entry> */
    public function expire(\DateTimeImmutable $at): array
    {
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

    private function repeat(string $operation, Amount $amount): Draw
    {
        $entries = $this->operations[$operation];
        $moved = Amount::zero($this->unit);
        $arrears = Amount::zero($this->unit);
        $reinstated = Amount::zero($this->unit);
        foreach ($entries as $entry) {
            $moved = $moved->minus($entry->amount);
            if ($entry->kind === Kind::Arrears) {
                $arrears = $arrears->minus($entry->amount);
            }
            if ($entry->kind === Kind::Reinstate) {
                $reinstated = $reinstated->plus($entry->amount);
            }
        }

        $partial = \str_starts_with($operation, 'void:') || \str_starts_with($operation, 'reinstate:') || \str_starts_with($operation, 'waive:');
        $recorded = $this->requested[$operation] ?? ($partial ? null : $moved->micros);
        if ($recorded !== null ? $recorded !== $amount->micros : $reinstated->micros > $amount->micros || $moved->micros > $amount->micros) {
            throw new \InvalidArgumentException("Operation {$operation} was recorded for another amount than {$amount->micros}");
        }
        $waived = Amount::zero($this->unit);
        foreach ($entries as $entry) {
            if ($entry->kind === Kind::Waive) {
                $waived = $waived->plus($entry->amount);
            }
        }
        $shortfall = match (true) {
            \str_starts_with($operation, 'reinstate:') => $amount->minus($reinstated),
            \str_starts_with($operation, 'waive:') => $amount->minus($waived),
            default => $arrears,
        };

        return new Draw($entries, $shortfall, repeated: true);
    }

    /** @param list<Entry> $entries */
    private function record(string $operation, array $entries, Amount $requested): void
    {
        if ($entries === []) {
            $this->operations[$operation] = [];
        }
        $this->requested[$operation] = $requested->micros;
    }

    private function assertNotRequested(string $operation): void
    {
        if (isset($this->requested[$operation])) {
            throw new \InvalidArgumentException("Operation {$operation} was already recorded");
        }
    }

    /** @return list<Entry> */
    private function settleAt(string $operation, \DateTimeImmutable $at): array
    {
        if ($this->arrears === 0 || isset($this->operations[$operation])) {
            return [];
        }

        $owed = new Amount($this->arrears, $this->unit);
        $paid = Amount::zero($this->unit);
        $entries = [];
        foreach ($this->burnOrder(product: null, at: $at) as $grant) {
            if ($owed->isZero()) {
                break;
            }
            $taken = $owed->min($this->remaining($grant->id));
            $entries[] = new Entry($operation, Kind::Settlement, $taken->negate(), $grant->id, $at);
            $owed = $owed->minus($taken);
            $paid = $paid->plus($taken);
        }
        foreach ($this->outstandingArrears() as $owing => $micros) {
            if (!$paid->isPositive()) {
                break;
            }
            if ($micros <= 0) {
                continue;
            }
            $share = $paid->min(new Amount($micros, $this->unit));
            $entries[] = new Entry($operation, Kind::Settlement, $share, grantId: null, at: $at, against: (string) $owing);
            $paid = $paid->minus($share);
        }

        return $this->commit($entries);
    }

    /** @return list<Grant> */
    private function burnOrder(?string $product, \DateTimeImmutable $at): array
    {
        $eligible = \array_values(\array_filter(
            $this->grants,
            fn (Grant $grant): bool => $this->remaining[$grant->id] > 0 && $grant->isActiveAt($at) && $grant->covers($product),
        ));

        \usort($eligible, static fn (Grant $a, Grant $b): int => ($a->priority <=> $b->priority)
            ?: (($a->scope === null) <=> ($b->scope === null))
            ?: (($a->expiresAt === null) <=> ($b->expiresAt === null))
            ?: ($a->expiresAt <=> $b->expiresAt)
            ?: ($a->source->burnRank() <=> $b->source->burnRank())
            ?: ($a->grantedAt <=> $b->grantedAt)
            ?: \strcmp($a->id, $b->id));

        return $eligible;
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

        foreach ($entries as $entry) {
            $this->assertUnit($entry->amount);
            if (isset($this->entries[$entry->key]) || isset($keys[$entry->key])) {
                throw new \InvalidArgumentException("Entry {$entry->key} is recorded twice");
            }
            $keys[$entry->key] = true;
            $this->assertShape($entry);

            if ($entry->grantId === null) {
                $arrearsChanges[] = $entry->amount->negate();
            } else {
                $grantChanges[$entry->grantId][] = $entry->amount;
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
        foreach ($this->outstandingArrears($entries) as $owing => $micros) {
            if ($micros < 0) {
                throw new \InvalidArgumentException("These entries settle more of {$owing}'s arrears than it owes");
            }
        }

        foreach ($entries as $entry) {
            $this->entries[$entry->key] = $entry;
            $this->operations[$entry->operation][] = $entry;
            if ($entry->kind === Kind::Expiry && $entry->grantId !== null) {
                $this->expired[$entry->grantId] = true;
            }
        }
        $this->remaining = \array_map(static fn (Amount $amount): int => $amount->micros, $remaining);
        $this->arrears = $arrears->micros;

        return $entries;
    }

    /**
     * @param list<Entry> $extra
     * @return array<string, int>
     */
    private function outstandingArrears(array $extra = []): array
    {
        $owed = [];
        $first = [];
        foreach ([...\array_values($this->entries), ...$extra] as $entry) {
            if ($entry->grantId !== null) {
                continue;
            }
            if ($entry->kind === Kind::Arrears) {
                $owed[$entry->operation] = ($owed[$entry->operation] ?? 0) - $entry->amount->micros;
                $first[$entry->operation] = \min($first[$entry->operation] ?? \PHP_INT_MAX, (int) $entry->at->format('Uv'));
            } elseif ($entry->against !== null) {
                $owed[$entry->against] = ($owed[$entry->against] ?? 0) - $entry->amount->micros;
            }
        }
        \uksort($owed, static fn (int|string $a, int|string $b): int => (($first[$a] ?? \PHP_INT_MAX) <=> ($first[$b] ?? \PHP_INT_MAX)) ?: \strcmp((string) $a, (string) $b));

        return \array_filter($owed, static fn (int $micros): bool => $micros !== 0);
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
            Kind::Arrears => $grant === null && $micros < 0,
            Kind::Settlement => $grant === null ? $micros > 0 && $entry->against !== null : $micros < 0,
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
