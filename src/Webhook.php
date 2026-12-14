<?php

declare(strict_types=1);

namespace Utopia\Pay;

use Utopia\Pay\Webhook\Type;

/** A verified processor event. Payment events carry a result; dispute and mandate events carry their object. */
final readonly class Webhook
{
    /** @param array<array-key, string> $metadata the event object's metadata */
    public function __construct(
        public string $id,
        public Type $type,
        public int $created,
        public ?Result $result = null,
        public ?Dispute $dispute = null,
        public ?Mandate $mandate = null,
        public array $metadata = [],
    ) {
    }
}
