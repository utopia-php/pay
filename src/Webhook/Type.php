<?php

declare(strict_types=1);

namespace Utopia\Pay\Webhook;

/** The processor events Pay parses into a typed webhook. */
enum Type: string
{
    case PaymentSucceeded = 'payment_succeeded';
    case PaymentFailed = 'payment_failed';
    case DisputeOpened = 'dispute_opened';
    case MandateUpdated = 'mandate_updated';
}
