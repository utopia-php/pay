<?php

declare(strict_types=1);

namespace Utopia\Pay\Charge;

use Utopia\Pay\Payload;

/** Who refused a charge, and why: the issuer, the network or the processor's own risk rules. */
final readonly class Outcome
{
    public function __construct(
        public ?string $type = null,
        public ?string $reason = null,
        public ?string $networkStatus = null,
        public ?string $riskLevel = null,
        public ?string $adviceCode = null,
        public ?string $rule = null,
    ) {
    }

    public static function fromPayload(Payload $data): self
    {
        return new self(
            type: $data->string('type'),
            reason: $data->string('reason'),
            networkStatus: $data->string('network_status'),
            riskLevel: $data->string('risk_level'),
            adviceCode: $data->string('advice_code'),
            rule: $data->reference('rule'),
        );
    }
}
