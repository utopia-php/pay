<?php

declare(strict_types=1);

namespace Utopia\Pay\Payment;

/**
 * A charge to make: what to charge, to whom, and whether the customer is there to authenticate it.
 * The idempotency key is required and must come from state saved before the charge, so a repeat
 * after a crash sends the same key and the processor returns the first outcome.
 */
final readonly class Request
{
    /** @param array<array-key, string> $metadata */
    public function __construct(
        public int $amount,
        public string $customerId,
        public string $paymentMethodId,
        public string $idempotencyKey,
        public bool $customerPresent = false,
        public ?string $paymentId = null,
        public ?string $mandateId = null,
        public array $metadata = [],
        public ?string $description = null,
        public ?string $statementDescriptor = null,
    ) {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('A charge amount must be positive');
        }
        if (\trim($idempotencyKey) === '') {
            throw new \InvalidArgumentException('A charge needs an idempotency key');
        }
    }
}
