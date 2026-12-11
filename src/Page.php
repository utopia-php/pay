<?php

declare(strict_types=1);

namespace Utopia\Pay;

/**
 * One page of a processor list, newest first. Pass `next()` as the cursor for the page after it.
 *
 * @template T of Charge|Payment
 */
final readonly class Page
{
    /** @param list<T> $items */
    public function __construct(
        public array $items,
        public bool $hasMore,
    ) {
    }

    public function next(): ?string
    {
        if (!$this->hasMore || $this->items === []) {
            return null;
        }

        return array_last($this->items)->id;
    }
}
