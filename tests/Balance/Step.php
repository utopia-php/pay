<?php

declare(strict_types=1);

namespace Utopia\Pay\Tests\Balance;

use Utopia\Pay\Balance\Amount;
use Utopia\Pay\Balance\Draw;
use Utopia\Pay\Balance\Entry;
use Utopia\Pay\Balance\Grant;
use Utopia\Pay\Balance\Ledger;

final readonly class Step
{
    public function __construct(
        public string $kind,
        public string $name = '',
        public int $micros = 0,
        public ?string $product = null,
        public string $target = '',
        public int $hour = 0,
        public ?Grant $grant = null,
        public string $debit = '',
    ) {
    }

    public function withMicros(int $micros): self
    {
        return new self($this->kind, $this->name, $micros, $this->product, $this->target, $this->hour, $this->grant, $this->debit);
    }

    public function at(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-01T00:00:00Z')->modify("+{$this->hour} hours");
    }

    /** @return list<string> */
    public function refs(): array
    {
        $grantId = $this->grant->id ?? '';

        return match ($this->kind) {
            'grant' => ['grant:' . $grantId, 'settle:grant:' . $grantId],
            'draw' => [$this->name],
            'settle' => ['settle:at:' . $this->at()->format('U.v')],
            'void' => ['void:' . $this->name],
            'waive' => ['waive:' . $this->name, 'correct:' . $this->target],
            'reinstate' => ['reinstate:' . $this->name, 'settle:reinstate:' . $this->name, 'correct:' . $this->debit, $this->debit],
            'correct' => ['correct:' . $this->target, 'settle:correct:' . $this->target, $this->target],
            'restate' => ['restate:' . $this->target . '|' . $this->name, 'settle:restate:' . $this->target . '|' . $this->name, 'restate:' . $this->target . '|'],
            default => [],
        };
    }

    /** @return Draw|list<Entry>|null */
    public function run(Ledger $ledger): Draw|array|null
    {
        $amount = new Amount($this->micros, $ledger->unit);
        if ($this->kind === 'advance') {
            $ledger->advance($this->at());

            return null;
        }

        return match ($this->kind) {
            'grant' => $ledger->grant($this->grant ?? throw new \LogicException('A grant step needs its grant')),
            'draw' => $ledger->draw($this->name, $amount, $this->product, $this->at()),
            'settle' => $ledger->settle($this->at()),
            'expire' => $ledger->expire($this->at()),
            'void' => $ledger->void($this->name, $this->target, $amount, $this->at()),
            'waive' => $ledger->waive($this->name, $this->target, $amount, $this->at()),
            'reinstate' => $ledger->reinstate($this->name, $this->target, $amount, $this->at(), $this->debit),
            'correct' => $ledger->correct($this->target, $amount, $this->at()),
            'restate' => $ledger->restate($this->target, $this->name, $amount, $this->at()),
            default => throw new \LogicException("Unknown step {$this->kind}"),
        };
    }
}
