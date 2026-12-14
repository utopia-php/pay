<?php

declare(strict_types=1);

namespace Utopia\Pay;

use Utopia\Pay\Result\Status;

/** The outcome of a payment, whether a charge returned it or a webhook reported it. */
final readonly class Result
{
    public function __construct(
        public Status $status,
        public string $paymentId,
        public int $amount = 0,
        public ?string $currency = null,
        public ?string $paymentMethodId = null,
        public ?Decline $decline = null,
    ) {
        if (($status === Status::Declined) !== ($decline instanceof Decline)) {
            throw new \InvalidArgumentException('A result carries a decline exactly when it is declined');
        }
    }
}
