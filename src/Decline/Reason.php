<?php

declare(strict_types=1);

namespace Utopia\Pay\Decline;

/** Why a card was refused, which decides whether the same card may be charged again. */
enum Reason: string
{
    /** The issuer may accept a later attempt: insufficient funds, a generic decline, try again later. */
    case Soft = 'soft';
    /** The issuer refused for good: never charge this card again. */
    case Hard = 'hard';
    /** The processor blocked the charge before it reached the network: never charge this card again off-session. */
    case Fraud = 'fraud';
    /** The issuer wants the customer to authenticate, which an off-session charge cannot do. */
    case Authentication = 'authentication';
}
