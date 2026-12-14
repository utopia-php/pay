<?php

declare(strict_types=1);

namespace Utopia\Pay\Result;

/** What a charge or a payment webhook did to the money, in Pay's terms rather than a processor's. */
enum Status: string
{
    case Paid = 'paid';
    case Processing = 'processing';
    case RequiresAuthentication = 'requires_authentication';
    case Declined = 'declined';
}
