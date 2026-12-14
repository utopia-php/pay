<?php

declare(strict_types=1);

namespace Utopia\Pay;

use Utopia\Pay\Charge\Outcome;
use Utopia\Pay\Decline\Reason;

/** A refused charge: its class, and the processor codes it was classified from. */
final readonly class Decline
{
    public function __construct(
        public Reason $reason,
        public ?string $code = null,
        public ?string $adviceCode = null,
        public ?string $paymentMethodId = null,
        public ?string $message = null,
        public ?Outcome $outcome = null,
    ) {
    }
}
