<?php

declare(strict_types=1);

namespace Utopia\Pay\Webhook\Refusal;

enum Reason: string
{
    /** The signature is missing, malformed or made with another secret. */
    case Unverified = 'unverified';
    /** The signature is genuine but its timestamp is outside the tolerance, as a replayed event's would be. */
    case Expired = 'expired';
    /** The signed body is not an event Pay can read. */
    case Malformed = 'malformed';
    /** A genuine event of a type Pay does not parse. */
    case Unsupported = 'unsupported';
}
