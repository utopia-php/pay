<?php

declare(strict_types=1);

namespace Utopia\Pay\Webhook;

use Utopia\Pay\Webhook\Refusal\Reason;

/** A webhook Pay will not act on. The event ID and type are only set once the signature has been verified. */
final readonly class Refusal
{
    public function __construct(
        public Reason $reason,
        public ?string $eventId = null,
        public ?string $eventType = null,
    ) {
    }
}
