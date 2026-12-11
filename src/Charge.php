<?php

declare(strict_types=1);

namespace Utopia\Pay;

use Utopia\Pay\Charge\Outcome;
use Utopia\Pay\Charge\Status;
use Utopia\Pay\Exception\InvalidResponse;

/** One attempt to move money: a payment makes one charge per confirmation. */
final readonly class Charge
{
    /** @param array<array-key, string> $metadata */
    public function __construct(
        public string $id,
        public int $amountRefunded = 0,
        public int $amount = 0,
        public ?string $currency = null,
        public ?Status $status = null,
        public ?int $created = null,
        public ?string $paymentId = null,
        public ?string $paymentMethodId = null,
        public ?string $failureCode = null,
        public ?Outcome $outcome = null,
        public array $metadata = [],
    ) {
    }

    public static function fromPayload(Payload $data): self
    {
        return new self(
            id: $data->string('id') ?? throw new InvalidResponse(message: 'Missing processor object ID', code: 502),
            amountRefunded: $data->integer('amount_refunded') ?? 0,
            amount: $data->integer('amount') ?? 0,
            currency: $data->string('currency'),
            status: $data->enumValue('status', Status::class),
            created: $data->integer('created'),
            paymentId: $data->reference('payment_intent'),
            paymentMethodId: $data->reference('payment_method'),
            failureCode: $data->string('failure_code'),
            outcome: ($object = $data->object('outcome')) === null ? null : Outcome::fromPayload($object),
            metadata: $data->metadata(),
        );
    }
}
