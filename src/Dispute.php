<?php

declare(strict_types=1);

namespace Utopia\Pay;

use Utopia\Pay\Exception\InvalidResponse;

final readonly class Dispute
{
    /** @param array<array-key, string> $metadata */
    public function __construct(
        public string $id,
        public ?string $paymentId = null,
        public array $metadata = [],
        public ?string $chargeId = null,
        public int $amount = 0,
        public ?string $currency = null,
        public ?string $reason = null,
        public ?string $status = null,
        public ?int $evidenceDueBy = null,
    ) {
    }

    public static function fromPayload(Payload $data): self
    {
        return new self(
            id: $data->string('id') ?? throw new InvalidResponse(message: 'Missing processor object ID', code: 502),
            paymentId: $data->reference('payment_intent'),
            metadata: $data->metadata(),
            chargeId: $data->reference('charge'),
            amount: $data->integer('amount') ?? 0,
            currency: $data->string('currency'),
            reason: $data->string('reason'),
            status: $data->string('status'),
            evidenceDueBy: $data->object('evidence_details')?->integer('due_by'),
        );
    }
}
