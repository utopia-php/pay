<?php

declare(strict_types=1);

namespace Utopia\Pay\Balance;

use Utopia\Pay\Balance\Entry\Kind;

final readonly class Entry
{
    public string $key;

    public function __construct(
        public string $operation,
        public Kind $kind,
        public Amount $amount,
        public ?string $grantId,
        public \DateTimeImmutable $at,
        public ?string $against = null,
    ) {
        if ($operation === '') {
            throw new \InvalidArgumentException('An entry needs the operation that wrote it');
        }
        $this->key = $operation . ':' . ($grantId ?? $kind->value) . ($against === null ? '' : '>' . $against);
    }
}
